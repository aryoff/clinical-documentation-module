import { Checkbox } from "@/Components/ui/checkbox";
import { Label } from "@/Components/ui/label";
import { Textarea } from "@/Components/ui/textarea";
import { useModuleT } from "@/hooks/useModuleT";
import { joinParts } from "../Support/ids";
import { selectClasses } from "./DiagnosisLineage";

export type SummaryReference = { kind: string; id: string };
export type SummarySectionState = { applicability: string; references: SummaryReference[]; note: string | null };
export type SummaryEditorSection = SummarySectionState & {
    section: string;
    required: boolean;
    options: (SummaryReference & { label: string; committed_at: string | null })[];
    stale: SummaryReference[];
    withheld: boolean;
};
export type SummaryEditorProps = { sections: SummaryEditorSection[] };
export type SummarySectionValues = Record<string, SummarySectionState>;

export const sectionValues = (sections: SummaryEditorSection[]): SummarySectionValues =>
    Object.fromEntries(sections.map(({ section, applicability, references, note }) => [section, { applicability, references, note }]));

/** The typed sections of an episode summary. An applicable section with nothing cited is shown as missing evidence. */
export const SummarySections = ({
    sections,
    values,
    onChange,
}: {
    sections: SummaryEditorSection[];
    values: SummarySectionValues;
    onChange: (section: string, value: SummarySectionState) => void;
}) => {
    const { t } = useModuleT();

    return <div className={"space-y-6"}>
        {sections.map(({ section, required, options, stale, withheld }) => {
            const value = values[section];
            const applicable = value.applicability === "applicable";
            const cited = (reference: SummaryReference) => value.references.some(({ id }) => id === reference.id);

            return <fieldset key={section} className={"space-y-3 rounded-md border p-4"} data-testid={joinParts("-", "summary-section", section)}>
                <legend className={"px-1 font-medium"}>{t(`summary.section.${section}`)}</legend>
                {required ? <p className={"text-xs text-muted-foreground"}>{t("summary.always_applicable")}</p> : <select
                    aria-label={joinParts(" ", t(`summary.section.${section}`), t("summary.applicability"))}
                    id={joinParts("_", "applicability", section)}
                    className={selectClasses}
                    value={value.applicability}
                    // An inapplicable section cites nothing.
                    onChange={(event) => onChange(section, { ...value, applicability: event.target.value, references: event.target.value === "applicable" ? value.references : [] })}
                >
                    <option value={"applicable"}>{t("summary.applicable")}</option>
                    <option value={"inapplicable"}>{t("summary.inapplicable")}</option>
                </select>}
                {applicable && <>
                    {withheld ? <p className={"text-sm text-muted-foreground"}>{t("summary.withheld")}</p> : options.length === 0 && <p className={"text-sm text-muted-foreground"}>{t("summary.nothing_to_cite")}</p>}
                    {/* A reference that stopped being citable would block the signature, so it stays visible until removed. */}
                    {stale.filter(cited).map((reference) => <Label key={reference.id} className={"flex items-center gap-2 font-normal text-destructive"}>
                        <Checkbox
                            id={joinParts("_", section, reference.id)}
                            checked
                            onCheckedChange={() => onChange(section, { ...value, references: value.references.filter(({ id }) => id !== reference.id) })}
                        />
                        {joinParts(" · ", t(`summary.kind.${reference.kind}`), t("summary.stale"))}
                    </Label>)}
                    {options.map((option) => <Label key={option.id} className={"flex items-center gap-2 font-normal"}>
                        <Checkbox
                            id={joinParts("_", section, option.id)}
                            checked={cited(option)}
                            onCheckedChange={(checked) => onChange(section, {
                                ...value,
                                references: checked === true
                                    ? [...value.references, { kind: option.kind, id: option.id }]
                                    : value.references.filter(({ id }) => id !== option.id),
                            })}
                        />
                        {joinParts(" · ", t(`summary.kind.${option.kind}`), option.label, option.committed_at ? new Date(option.committed_at).toLocaleString() : "")}
                    </Label>)}
                    {value.references.length === 0 && <p className={"text-sm text-destructive"}>{t("summary.evidence_missing")}</p>}
                </>}
                <Textarea
                    aria-label={joinParts(" ", t(`summary.section.${section}`), t("summary.note"))}
                    id={joinParts("_", "note", section)}
                    placeholder={t("summary.note")}
                    value={value.note ?? ""}
                    onChange={(event) => onChange(section, { ...value, note: event.target.value === "" ? null : event.target.value })}
                />
            </fieldset>;
        })}
    </div>;
};
