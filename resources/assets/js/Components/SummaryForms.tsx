import { router } from "@inertiajs/react";
import { type FormEvent, useState } from "react";
import { FileLock2 } from "lucide-react";
import { Button } from "@/Components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card";
import { Input } from "@/Components/ui/input";
import { Label } from "@/Components/ui/label";
import { useModuleT } from "@/hooks/useModuleT";
import { type SummaryEditorProps, SummarySections, type SummarySectionState, sectionValues } from "./SummarySections";

/** A datetime-local input takes local wall time without an offset. */
export const localInput = (iso: string): string => {
    const date = new Date(iso);

    return new Date(date.getTime() - date.getTimezoneOffset() * 60_000).toISOString().slice(0, 16);
};

export const Errors = ({ errors }: { errors: Record<string, string> }) => <>
    {Object.values(errors).map((error) => <p key={error} className={"text-sm text-destructive"}>{error}</p>)}
</>;

/** Authoring a draft Resume Medis: its sections, the clinical time it describes, and the signature that attests it. */
export const SummaryDraft = ({ document, editor }: {
    document: { id: string; payload: Record<string, unknown>; encountered_at: string };
    editor: SummaryEditorProps;
}) => {
    const { t } = useModuleT();
    const [values, setValues] = useState(() => sectionValues(editor.sections));
    const [clinicalTime, setClinicalTime] = useState(() => localInput(document.encountered_at));
    const [unsaved, setUnsaved] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    // One request at a time: a second press must not sign twice.
    const guard = { onStart: () => setProcessing(true), onFinish: () => setProcessing(false) };

    const change = (section: string, value: SummarySectionState) => {
        setValues((current) => ({ ...current, [section]: value }));
        setUnsaved(true);
    };
    const save = (event: FormEvent) => {
        event.preventDefault();
        router.put(route("clinicaldocumentation.update", document.id), {
            payload: { ...document.payload, sections: values },
            encountered_at: new Date(clinicalTime).toISOString(),
        }, { ...guard, preserveScroll: true, onError: setErrors, onSuccess: () => { setErrors({}); setUnsaved(false); } });
    };

    return <Card>
        <CardHeader>
            <CardTitle>{t("summary.title")}</CardTitle>
            <CardDescription>{t("summary.draft_description")}</CardDescription>
        </CardHeader>
        <CardContent>
            <form className={"space-y-6"} onSubmit={save}>
                <div className={"space-y-2"}>
                    <Label htmlFor={"clinical_time"}>{t("summary.clinical_time")}</Label>
                    <Input id={"clinical_time"} type={"datetime-local"} required value={clinicalTime} onChange={(event) => { setClinicalTime(event.target.value); setUnsaved(true); }} />
                </div>
                <SummarySections sections={editor.sections} values={values} onChange={change} />
                <Errors errors={errors} />
                <Button id={"save_summary"} className={"w-full"} disabled={processing}>{t("summary.save_draft")}</Button>
                {route().has("clinicaldocumentation.submit") && <>
                    <p className={"text-sm"}>{t("summary.attestation")}</p>
                    {unsaved && <p className={"text-xs text-muted-foreground"}>{t("summary.save_before_signing")}</p>}
                    <Button
                        id={"sign_summary"}
                        type={"button"}
                        variant={"destructive"}
                        className={"w-full"}
                        disabled={unsaved || processing}
                        onClick={() => router.post(route("clinicaldocumentation.submit", document.id), {}, { ...guard, onError: setErrors })}
                    >
                        <FileLock2 className={"mr-1 size-4"} />{t("summary.sign")}</Button>
                </>}
            </form>
        </CardContent>
    </Card>;
};

/** Correcting a signed Resume Medis: a signed addendum restating only the sections that changed. */
export const SummaryCorrection = ({ documentId, editor }: { documentId: string; editor: SummaryEditorProps }) => {
    const { t } = useModuleT();
    const [values, setValues] = useState(() => sectionValues(editor.sections));
    const [changed, setChanged] = useState<string[]>([]);
    const [reason, setReason] = useState("");
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        router.post(route("clinicaldocumentation.amend", documentId), {
            reason,
            payload: { sections: Object.fromEntries(changed.map((section) => [section, values[section]])) },
            encountered_at: new Date().toISOString(),
        }, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onError: setErrors,
            onSuccess: () => { setErrors({}); setChanged([]); setReason(""); },
        });
    };

    return <Card className={"mt-4"}>
        <CardHeader>
            <CardTitle className={"text-base"}>{t("summary.correct_title")}</CardTitle>
            <CardDescription>{t("summary.correct_description")}</CardDescription>
        </CardHeader>
        <CardContent>
            <form className={"space-y-6"} onSubmit={submit}>
                <SummarySections
                    sections={editor.sections}
                    values={values}
                    onChange={(section, value) => {
                        setValues((current) => ({ ...current, [section]: value }));
                        setChanged((current) => current.includes(section) ? current : [...current, section]);
                    }}
                />
                <div className={"space-y-2"}>
                    <Label htmlFor={"correction_reason"}>{t("shared.reason")}</Label>
                    <Input id={"correction_reason"} required value={reason} onChange={(event) => setReason(event.target.value)} />
                </div>
                <p className={"text-sm"}>{t("summary.attestation")}</p>
                <Errors errors={errors} />
                <Button id={"sign_correction"} className={"w-full"} disabled={processing || changed.length === 0}>{t("summary.sign_addendum")}</Button>
            </form>
        </CardContent>
    </Card>;
};
