import type { FormDataConvertible } from "@inertiajs/core";
import { router } from "@inertiajs/react";
import { type FormEvent, useState } from "react";
import { FileLock2 } from "lucide-react";
import { Button } from "@/Components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/Components/ui/card";
import { Input } from "@/Components/ui/input";
import { Label } from "@/Components/ui/label";
import { Textarea } from "@/Components/ui/textarea";
import { useModuleT } from "@/hooks/useModuleT";
import { joinParts } from "../Support/ids";
import { selectClasses } from "./DiagnosisLineage";
import { Errors, localInput } from "./SummaryForms";

type Line = {
    line_id?: string;
    coding_system?: string;
    code?: string;
    display?: string;
    performed_at?: string | null;
    result?: { value?: string | number | null; unit?: string | null } | null;
    note?: string | null;
};
type Referral = {
    category?: string;
    service?: { code?: string | null; display?: string };
    destination?: { facility_reference?: string | null; facility_name?: string | null; constraints?: string | null } | null;
    planned_from?: string;
    planned_until?: string | null;
    reason?: string;
    non_specialist_justification?: { category?: string; reason?: string } | null;
};
type FactState = { applicability: string; value: unknown; observed_at: string | null; note: string | null };
export type PrimaryCareEditorFact = FactState & {
    fact: string;
    type: "text" | "coded" | "quantity" | "procedures" | "referral";
    required: boolean;
    unit?: string;
    options?: string[];
};
export type PrimaryCareEditorProps = { facts: PrimaryCareEditorFact[] };

const REFERRAL_CATEGORIES = ["specialist", "special_category"];
const JUSTIFICATION_CATEGORIES = ["time", "age", "complication", "comorbidity"];

const factValues = (facts: PrimaryCareEditorFact[]): Record<string, FactState> =>
    Object.fromEntries(facts.map(({ fact, applicability, value, observed_at, note }) => [fact, { applicability, value, observed_at, note }]));

const blankToNull = (text: string): string | null => text === "" ? null : text;

const lineResult = (result: Line["result"]) => {
    const value = result?.value ?? "";
    if (value === "") {
        return null;
    }
    const unit = result?.unit || null;
    // A number with a unit is a measurement; anything else is kept as written.
    const measured = unit !== null && Number.isFinite(Number(value));

    return { value: measured ? Number(value) : String(value), unit };
};

const isEmpty = (value: unknown): boolean => value === null || value === undefined || value === "" || (Array.isArray(value) && value.length === 0);

/** Whether a correction says anything about the signed fact, by the provider's rule: an empty value never replaces a signed one. */
const states = (signed: FactState, state: FactState): boolean => state.applicability === "inapplicable" || !isEmpty(state.value)
    || (isEmpty(signed.value) && (state.applicability !== signed.applicability || state.note !== signed.note));

/** The stored form of one fact: an empty field is no value, never an empty string. */
const factPayload = ({ type, unit }: PrimaryCareEditorFact, { applicability, value, observed_at, note }: FactState) => {
    const stored = applicability === "inapplicable" || isEmpty(value)
        ? null
        : (type === "procedures" ? (value as Line[]).map((line) => ({ ...line, result: lineResult(line.result) })) : value) as FormDataConvertible;

    return {
        applicability,
        value: stored,
        ...(type === "quantity" ? { unit } : {}),
        // Only a value was observed at a time.
        ...(observed_at && stored !== null ? { observed_at } : {}),
        note,
    };
};

const Field = ({ id, label, value, onChange, type = "text" }: { id: string; label: string; value: string; onChange: (value: string) => void; type?: string }) =>
    <div className={"space-y-1"}>
        <Label htmlFor={id}>{label}</Label>
        <Input id={id} type={type} value={value} onChange={(event) => onChange(event.target.value)} />
    </div>;

const Procedures = ({ lines, onChange }: { lines: Line[]; onChange: (lines: Line[]) => void }) => {
    const { t } = useModuleT();
    const change = (index: number, patch: Line) => onChange(lines.map((line, at) => at === index ? { ...line, ...patch } : line));

    return <div className={"space-y-3"}>
        {lines.map((line, index) => <div key={line.line_id ?? index} className={"grid gap-3 rounded-md border p-3 md:grid-cols-3"}>
            <Field id={joinParts("_", "procedure_system", index)} label={t("primary_care.procedure.coding_system")} value={line.coding_system ?? ""} onChange={(coding_system) => change(index, { coding_system })} />
            <Field id={joinParts("_", "procedure_code", index)} label={t("primary_care.procedure.code")} value={line.code ?? ""} onChange={(code) => change(index, { code })} />
            <Field id={joinParts("_", "procedure_display", index)} label={t("primary_care.procedure.display")} value={line.display ?? ""} onChange={(display) => change(index, { display })} />
            <Field id={joinParts("_", "procedure_performed_at", index)} type={"datetime-local"} label={t("primary_care.procedure.performed_at")} value={line.performed_at ? localInput(line.performed_at) : ""} onChange={(at) => change(index, { performed_at: at === "" ? null : new Date(at).toISOString() })} />
            <Field id={joinParts("_", "procedure_result", index)} label={t("primary_care.procedure.result")} value={String(line.result?.value ?? "")} onChange={(value) => change(index, { result: { ...line.result, value } })} />
            <Field id={joinParts("_", "procedure_unit", index)} label={t("primary_care.procedure.unit")} value={line.result?.unit ?? ""} onChange={(unit) => change(index, { result: { ...line.result, unit } })} />
            <Button type={"button"} variant={"outline"} size={"sm"} onClick={() => onChange(lines.filter((_, at) => at !== index))}>{t("primary_care.procedure.remove")}</Button>
        </div>)}
        <Button type={"button"} variant={"outline"} size={"sm"} id={"add_procedure"} onClick={() => onChange([...lines, { coding_system: "ICD-9-CM" }])}>{t("primary_care.procedure.add")}</Button>
    </div>;
};

const ReferralFields = ({ referral, onChange }: { referral: Referral | null; onChange: (referral: Referral | null) => void }) => {
    const { t } = useModuleT();
    const patch = (next: Referral) => onChange({ ...referral, ...next });
    const destination = (next: NonNullable<Referral["destination"]>) => {
        const merged = { ...referral?.destination, ...next };
        patch({ destination: Object.values(merged).some(Boolean) ? merged : null });
    };
    const justification = referral?.non_specialist_justification;

    return <div className={"grid gap-3 md:grid-cols-2"}>
        <div className={"space-y-1"}>
            <Label htmlFor={"referral_category"}>{t("primary_care.referral.category")}</Label>
            <select id={"referral_category"} className={selectClasses} value={referral?.category ?? ""} onChange={(event) => event.target.value === "" ? onChange(null) : patch({ category: event.target.value })}>
                <option value={""}>{t("primary_care.referral.none")}</option>
                {REFERRAL_CATEGORIES.map((category) => <option key={category} value={category}>{t(`primary_care.referral_category.${category}`)}</option>)}
            </select>
        </div>
        {referral && <>
            <Field id={"referral_service"} label={t("primary_care.referral.service")} value={referral.service?.display ?? ""} onChange={(display) => patch({ service: { ...referral.service, display } })} />
            <Field id={"referral_service_code"} label={t("primary_care.referral.service_code")} value={referral.service?.code ?? ""} onChange={(code) => patch({ service: { ...referral.service, code: blankToNull(code) } })} />
            <Field id={"referral_facility"} label={t("primary_care.referral.facility_name")} value={referral.destination?.facility_name ?? ""} onChange={(name) => destination({ facility_name: blankToNull(name) })} />
            <Field id={"referral_constraints"} label={t("primary_care.referral.constraints")} value={referral.destination?.constraints ?? ""} onChange={(constraints) => destination({ constraints: blankToNull(constraints) })} />
            <Field id={"referral_from"} type={"date"} label={t("primary_care.referral.planned_from")} value={referral.planned_from ?? ""} onChange={(planned_from) => patch({ planned_from })} />
            <Field id={"referral_until"} type={"date"} label={t("primary_care.referral.planned_until")} value={referral.planned_until ?? ""} onChange={(until) => patch({ planned_until: blankToNull(until) })} />
            <Field id={"referral_reason"} label={t("primary_care.referral.reason")} value={referral.reason ?? ""} onChange={(reason) => patch({ reason })} />
            <div className={"space-y-1"}>
                <Label htmlFor={"referral_justification"}>{t("primary_care.referral.justification")}</Label>
                <select id={"referral_justification"} className={selectClasses} value={justification?.category ?? ""} onChange={(event) => patch({ non_specialist_justification: event.target.value === "" ? null : { ...justification, category: event.target.value } })}>
                    <option value={""}>{t("primary_care.referral.no_justification")}</option>
                    {JUSTIFICATION_CATEGORIES.map((category) => <option key={category} value={category}>{t(`primary_care.justification.${category}`)}</option>)}
                </select>
            </div>
            {justification && <Field id={"referral_justification_reason"} label={t("primary_care.referral.justification_reason")} value={justification.reason ?? ""} onChange={(reason) => patch({ non_specialist_justification: { ...justification, reason } })} />}
        </>}
    </div>;
};

/** The typed facts of a primary-care visit. An applicable fact with no value is shown as missing. */
const PrimaryCareFields = ({ facts, values, signed, onChange }: {
    facts: PrimaryCareEditorFact[];
    values: Record<string, FactState>;
    /** The signed facts, when correcting them. */
    signed?: Record<string, FactState>;
    onChange: (fact: string, state: FactState) => void;
}) => {
    const { t } = useModuleT();

    return <div className={"space-y-4"}>
        {facts.map(({ fact, type, required, unit, options }) => {
            const state = values[fact];
            const set = (value: unknown) => onChange(fact, { ...state, value });
            const name = t(`primary_care.fact.${fact}`);
            const id = joinParts("_", "fact", fact);
            const emptyHint = signed === undefined || isEmpty(signed[fact].value)
                ? "primary_care.value_missing"
                : (required ? "primary_care.value_stands_required" : "primary_care.value_stands");

            return <fieldset key={fact} className={"space-y-2 rounded-md border p-4"} data-testid={joinParts("-", "primary-care-fact", fact)}>
                <legend className={"px-1 font-medium"}>{name}</legend>
                {!required && <select
                    aria-label={joinParts(" ", name, t("primary_care.applicability"))}
                    id={joinParts("_", "applicability", fact)}
                    className={selectClasses}
                    value={state.applicability}
                    // An inapplicable fact carries no value.
                    onChange={(event) => onChange(fact, { ...state, applicability: event.target.value, value: event.target.value === "applicable" ? state.value : null })}
                >
                    <option value={"applicable"}>{t("primary_care.applicable")}</option>
                    <option value={"inapplicable"}>{t("primary_care.inapplicable")}</option>
                </select>}
                {state.applicability === "applicable" && <>
                    {type === "text" && <Textarea id={id} aria-label={name} value={(state.value as string | null) ?? ""} onChange={(event) => set(blankToNull(event.target.value))} />}
                    {type === "coded" && <select id={id} aria-label={name} className={selectClasses} value={(state.value as string | null) ?? ""} onChange={(event) => set(blankToNull(event.target.value))}>
                        <option value={""}>{t("primary_care.not_stated")}</option>
                        {(options ?? []).map((option) => <option key={option} value={option}>{t(`primary_care.option.${option}`)}</option>)}
                    </select>}
                    {type === "quantity" && <div className={"flex items-center gap-2"}>
                        <Input id={id} aria-label={name} type={"number"} step={"any"} min={0} value={(state.value as number | null) ?? ""} onChange={(event) => set(event.target.value === "" ? null : Number(event.target.value))} />
                        <span className={"text-sm text-muted-foreground"}>{unit}</span>
                    </div>}
                    {type === "procedures" && <Procedures lines={(state.value as Line[] | null) ?? []} onChange={(lines) => set(lines.length === 0 ? null : lines)} />}
                    {type === "referral" && <ReferralFields referral={state.value as Referral | null} onChange={set} />}
                    {isEmpty(state.value) && <p className={"text-sm text-destructive"}>{t(emptyHint)}</p>}
                </>}
                <Input aria-label={joinParts(" ", name, t("primary_care.note"))} id={joinParts("_", "note", fact)} placeholder={t("primary_care.note")} value={state.note ?? ""} onChange={(event) => onChange(fact, { ...state, note: blankToNull(event.target.value) })} />
            </fieldset>;
        })}
    </div>;
};

/** Authoring a draft primary-care record: its facts, the clinical time they describe, and the signature. */
export const PrimaryCareDraft = ({ document, editor }: {
    document: { id: string; payload: Record<string, unknown>; encountered_at: string };
    editor: PrimaryCareEditorProps;
}) => {
    const { t } = useModuleT();
    const [values, setValues] = useState(() => factValues(editor.facts));
    const [clinicalTime, setClinicalTime] = useState(() => localInput(document.encountered_at));
    const [unsaved, setUnsaved] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    // One request at a time: a second press must not sign twice.
    const guard = { onStart: () => setProcessing(true), onFinish: () => setProcessing(false) };

    const save = (event: FormEvent) => {
        event.preventDefault();
        router.put(route("clinicaldocumentation.update", document.id), {
            payload: { ...document.payload, facts: Object.fromEntries(editor.facts.map((fact) => [fact.fact, factPayload(fact, values[fact.fact])])) },
            encountered_at: new Date(clinicalTime).toISOString(),
        }, { ...guard, preserveScroll: true, onError: setErrors, onSuccess: () => { setErrors({}); setUnsaved(false); } });
    };

    return <Card>
        <CardHeader>
            <CardTitle>{t("primary_care.title")}</CardTitle>
            <CardDescription>{t("primary_care.draft_description")}</CardDescription>
        </CardHeader>
        <CardContent>
            <form className={"space-y-6"} onSubmit={save}>
                <div className={"space-y-2"}>
                    <Label htmlFor={"clinical_time"}>{t("primary_care.clinical_time")}</Label>
                    <Input id={"clinical_time"} type={"datetime-local"} required value={clinicalTime} onChange={(event) => { setClinicalTime(event.target.value); setUnsaved(true); }} />
                </div>
                <PrimaryCareFields facts={editor.facts} values={values} onChange={(fact, state) => { setValues((current) => ({ ...current, [fact]: state })); setUnsaved(true); }} />
                <Errors errors={errors} />
                <Button id={"save_primary_care"} className={"w-full"} disabled={processing}>{t("primary_care.save_draft")}</Button>
                {route().has("clinicaldocumentation.submit") && <>
                    <p className={"text-sm"}>{t("primary_care.attestation")}</p>
                    {unsaved && <p className={"text-xs text-muted-foreground"}>{t("primary_care.save_before_signing")}</p>}
                    <Button
                        id={"sign_primary_care"}
                        type={"button"}
                        variant={"destructive"}
                        className={"w-full"}
                        disabled={unsaved || processing}
                        onClick={() => router.post(route("clinicaldocumentation.submit", document.id), {}, { ...guard, onError: setErrors })}
                    >
                        <FileLock2 className={"mr-1 size-4"} />{t("primary_care.sign")}</Button>
                </>}
            </form>
        </CardContent>
    </Card>;
};

/** Correcting a signed primary-care record: a signed addendum restating only the facts that changed. */
export const PrimaryCareCorrection = ({ documentId, editor }: { documentId: string; editor: PrimaryCareEditorProps }) => {
    const { t } = useModuleT();
    const [values, setValues] = useState(() => factValues(editor.facts));
    const [changed, setChanged] = useState<string[]>([]);
    const [reason, setReason] = useState("");
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    const signed = factValues(editor.facts);
    const restated = editor.facts.filter(({ fact }) => changed.includes(fact) && states(signed[fact], values[fact]));

    const submit = (event: FormEvent) => {
        event.preventDefault();
        router.post(route("clinicaldocumentation.amend", documentId), {
            reason,
            payload: { facts: Object.fromEntries(restated.map((fact) => [fact.fact, factPayload(fact, values[fact.fact])])) },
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
            <CardTitle className={"text-base"}>{t("primary_care.correct_title")}</CardTitle>
            <CardDescription>{t("primary_care.correct_description")}</CardDescription>
        </CardHeader>
        <CardContent>
            <form className={"space-y-6"} onSubmit={submit}>
                <PrimaryCareFields
                    facts={editor.facts}
                    values={values}
                    signed={signed}
                    onChange={(fact, state) => {
                        setValues((current) => ({ ...current, [fact]: state }));
                        setChanged((current) => current.includes(fact) ? current : [...current, fact]);
                    }}
                />
                <div className={"space-y-2"}>
                    <Label htmlFor={"correction_reason"}>{t("shared.reason")}</Label>
                    <Input id={"correction_reason"} required value={reason} onChange={(event) => setReason(event.target.value)} />
                </div>
                <p className={"text-sm"}>{t("primary_care.attestation")}</p>
                <Errors errors={errors} />
                <Button id={"sign_primary_care_correction"} className={"w-full"} disabled={processing || restated.length === 0}>{t("primary_care.sign_addendum")}</Button>
            </form>
        </CardContent>
    </Card>;
};
