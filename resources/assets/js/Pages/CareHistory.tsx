import { Head, router, usePage } from "@inertiajs/react";
import { type FormEvent, type ReactNode, useCallback, useEffect, useState } from "react";
import { History, ShieldCheck } from "lucide-react";
import { Alert, AlertDescription } from "@/Components/ui/alert";
import { Button } from "@/Components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card";
import { Input } from "@/Components/ui/input";
import { Label } from "@/Components/ui/label";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout/AuthenticatedLayout";
import Content from "@/Layouts/AuthenticatedLayout/Components/Content";
import { useModuleT } from "@/hooks/useModuleT";
import { selectClasses } from "../Components/DiagnosisLineage";

type Session = { session_id: string; registration_id: string; episode_reference_id: string; expires_at: string };
type Consent = { consent_id: string; recorded_at: string };
type Props = { handoffId: string; session: Session | null; consent: Consent | null };
type LaunchResult = { outcome: string; reason?: string; url?: string; expires_at?: string | null };

/** How often an open viewer asks the session authority whether it may stay open. */
export const STATE_POLL_MS = 10_000;
// The provider page gets scripts and its own origin, and learns nothing about the page that embeds it.
const VIEWER_SANDBOX = "allow-scripts allow-same-origin allow-forms";

const CareHistory = ({ handoffId, session, consent }: Props) => {
    const { t } = useModuleT();
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    // The link lives only in this component's memory: not in props, Inertia history state or browser storage.
    const [viewer, setViewer] = useState<{ url: string; closesAt: number; closesBecause: string } | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [launching, setLaunching] = useState(false);
    const [givenBy, setGivenBy] = useState("patient");
    const [evidence, setEvidence] = useState("");
    const [reason, setReason] = useState("");
    const sessionId = session?.session_id;

    const close = useCallback((because: string | null) => {
        setViewer(null);
        setNotice(because);
        // An ended session cannot be used again: reload so a new one can be requested.
        if (because === "session_expired") {
            router.reload();
        }
    }, []);

    // Consent withdrawn or session replaced, as this page learns it from the server.
    useEffect(() => {
        setViewer(null);
    }, [sessionId, consent?.consent_id]);

    useEffect(() => {
        if (viewer === null || sessionId === undefined) {
            return;
        }
        // Anything but a clear yes closes it, including a signed-out or unreachable application.
        const poll = window.setInterval(() => {
            window.axios.get(route("clinicaldocumentation.care-history.sessions.state", sessionId)).then(
                ({ data }) => {
                    if (data?.viewer_permitted !== true) {
                        close(data?.reason ?? "unconfirmed");
                    }
                },
                () => close("unconfirmed"),
            );
        }, STATE_POLL_MS);
        const expiry = window.setTimeout(() => close(viewer.closesBecause), Math.max(0, viewer.closesAt - Date.now()));

        return () => {
            window.clearInterval(poll);
            window.clearTimeout(expiry);
        };
    }, [viewer, sessionId, close]);

    const launch = async () => {
        if (session === null) {
            return;
        }
        setLaunching(true);
        close(null);
        try {
            const { data } = await window.axios.post<LaunchResult>(route("clinicaldocumentation.care-history.sessions.launch", session.session_id), {
                registration_id: session.registration_id,
                episode_reference_id: session.episode_reference_id,
            });
            if (data.outcome === "ready" && data.url) {
                const sessionEnds = Date.parse(session.expires_at);
                const linkEnds = Date.parse(data.expires_at ?? "");
                setViewer(linkEnds < sessionEnds
                    ? { url: data.url, closesAt: linkEnds, closesBecause: "provider_expired" }
                    : { url: data.url, closesAt: sessionEnds, closesBecause: "session_expired" });
            } else {
                close(data.reason ?? "unconfirmed");
            }
        } catch {
            close("unconfirmed");
        } finally {
            setLaunching(false);
        }
    };

    const recordConsent = (event: FormEvent) => {
        event.preventDefault();
        router.post(route("clinicaldocumentation.care-history.consents.store", session!.session_id), {
            purpose: "external-care-history",
            given_by: givenBy,
            evidence_reference: evidence,
        });
    };

    const withdraw = (event: FormEvent) => {
        event.preventDefault();
        // Closed before the server answers: withdrawal never waits.
        close("consent_withdrawn");
        router.post(route("clinicaldocumentation.care-history.consents.withdraw", consent!.consent_id), { reason });
    };

    const endSession = () => {
        close("session_closed");
        router.post(route("clinicaldocumentation.care-history.sessions.close", session!.session_id));
    };

    return <>
        <Head title={t("care_history.title")} />
        <p className={"mb-6 text-sm text-muted-foreground"}>{t("care_history.purpose")}</p>
        {errors.care_history && <Alert variant={"destructive"} className={"mb-6"}><AlertDescription>{errors.care_history}</AlertDescription></Alert>}
        {notice && <Alert className={"mb-6"} data-testid={"care-history-notice"}><AlertDescription>{t(`care_history.reason.${notice}`)}</AlertDescription></Alert>}

        {session === null && route().has("clinicaldocumentation.care-history.sessions.store") &&
            <Button onClick={() => router.post(route("clinicaldocumentation.care-history.sessions.store"), { handoff_id: handoffId })}>
                <History className={"mr-1 size-4"} />{t("care_history.request_access")}</Button>}

        {session !== null && <div className={"space-y-4"}>
            <Card>
                <CardHeader>
                    <ShieldCheck className={"size-5 text-primary"} />
                    <CardTitle className={"text-base"}>{t("care_history.session")}</CardTitle>
                    <CardDescription>{t("care_history.session_expires", { at: new Date(session.expires_at).toLocaleString() })}</CardDescription>
                </CardHeader>
                <CardContent className={"space-y-4"}>
                    {consent === null && route().has("clinicaldocumentation.care-history.consents.store") && <form className={"grid gap-4 md:grid-cols-2"} onSubmit={recordConsent}>
                        <p className={"text-sm text-muted-foreground md:col-span-2"}>{t("care_history.consent_explanation")}</p>
                        <div className={"space-y-2"}>
                            <Label htmlFor={"given_by"}>{t("care_history.given_by")}</Label>
                            <select id={"given_by"} className={selectClasses} value={givenBy} onChange={(event) => setGivenBy(event.target.value)}>
                                <option value={"patient"}>{t("care_history.given_by_patient")}</option>
                                <option value={"representative"}>{t("care_history.given_by_representative")}</option>
                            </select>
                        </div>
                        <div className={"space-y-2"}>
                            <Label htmlFor={"evidence_reference"}>{t("care_history.evidence_reference")}</Label>
                            <Input id={"evidence_reference"} required value={evidence} onChange={(event) => setEvidence(event.target.value)} />
                        </div>
                        <div className={"md:col-span-2"}><Button>{t("care_history.record_consent")}</Button></div>
                    </form>}
                    {consent !== null && <>
                        <p className={"text-sm"}>{t("care_history.consent_recorded", { at: new Date(consent.recorded_at).toLocaleString() })}</p>
                        {route().has("clinicaldocumentation.care-history.consents.withdraw") && <form className={"flex flex-wrap items-end gap-3"} onSubmit={withdraw}>
                            <div className={"space-y-2"}>
                                <Label htmlFor={"withdrawal_reason"}>{t("care_history.withdrawal_reason")}</Label>
                                <Input id={"withdrawal_reason"} required value={reason} onChange={(event) => setReason(event.target.value)} />
                            </div>
                            <Button variant={"outline"}>{t("care_history.withdraw_consent")}</Button>
                        </form>}
                    </>}
                    <div className={"flex flex-wrap gap-2"}>
                        {consent !== null && route().has("clinicaldocumentation.care-history.sessions.launch") &&
                            <Button onClick={launch} disabled={launching}>{t("care_history.open_viewer")}</Button>}
                        {viewer !== null && <Button variant={"outline"} onClick={() => close(null)}>{t("care_history.close_viewer")}</Button>}
                        {route().has("clinicaldocumentation.care-history.sessions.close") &&
                            <Button variant={"outline"} onClick={endSession}>{t("care_history.end_session")}</Button>}
                    </div>
                </CardContent>
            </Card>
            {viewer !== null && <iframe
                title={t("care_history.viewer_title")}
                src={viewer.url}
                className={"h-[70vh] w-full rounded-md border"}
                sandbox={VIEWER_SANDBOX}
                referrerPolicy={"no-referrer"}
            />}
        </div>}
    </>;
};

CareHistory.layout = (page: ReactNode) => (
    <AuthenticatedLayout header={(t) => t("care_history.title")}>
        <Content>{page}</Content>
    </AuthenticatedLayout>
);

export default CareHistory;
