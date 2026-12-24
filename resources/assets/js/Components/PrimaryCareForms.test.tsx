import { fireEvent, render, screen, within } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { router } from "@inertiajs/react";
import { PrimaryCareCorrection, PrimaryCareDraft, type PrimaryCareEditorProps } from "./PrimaryCareForms";

vi.mock("@inertiajs/react", () => ({ router: { put: vi.fn(), post: vi.fn() } }));
vi.mock("@/hooks/useModuleT", () => ({ useModuleT: () => ({ t: (key: string) => key }) }));

const blank = { applicability: "applicable", value: null, observed_at: null, note: null };
const editor: PrimaryCareEditorProps = {
    facts: [
        { ...blank, fact: "concern", type: "text", required: true },
        { ...blank, fact: "body_temperature", type: "quantity", required: false, unit: "Cel" },
        { ...blank, fact: "waist_circumference", type: "quantity", required: false, unit: "cm" },
        { ...blank, fact: "referral", type: "referral", required: false },
    ],
};
const document = { id: "doc-1", payload: { facts: {} }, encountered_at: "2026-03-05T10:00:00+00:00" };

const fact = (name: string) => within(screen.getByTestId(`primary-care-fact-${name}`));

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal("route", (name?: string) => name ?? { has: () => true });
});

describe("primary-care record forms", () => {
    it("tells a missing fact from an inapplicable one and saves values with their units before signing", () => {
        render(<PrimaryCareDraft document={document} editor={editor} />);
        expect(fact("concern").getByText("primary_care.value_missing")).toBeTruthy();
        expect(fact("concern").queryByRole("combobox")).toBeNull();

        fireEvent.change(fact("concern").getByRole("textbox", { name: "primary_care.fact.concern" }), { target: { value: "Fever" } });
        fireEvent.change(fact("body_temperature").getByRole("spinbutton"), { target: { value: "38.4" } });
        fireEvent.change(fact("waist_circumference").getByRole("combobox"), { target: { value: "inapplicable" } });
        expect(fact("waist_circumference").queryByText("primary_care.value_missing")).toBeNull();
        expect((screen.getByRole("button", { name: "primary_care.sign" }) as HTMLButtonElement).disabled).toBe(true);

        fireEvent.click(screen.getByRole("button", { name: "primary_care.save_draft" }));
        expect(router.put).toHaveBeenCalledWith("clinicaldocumentation.update", {
            payload: {
                facts: {
                    concern: { applicability: "applicable", value: "Fever", note: null },
                    body_temperature: { applicability: "applicable", value: 38.4, unit: "Cel", note: null },
                    waist_circumference: { applicability: "inapplicable", value: null, unit: "cm", note: null },
                    referral: { applicability: "applicable", value: null, note: null },
                },
            },
            encountered_at: "2026-03-05T10:00:00.000Z",
        }, expect.anything());
    });

    it("restates only the changed facts in a signed correction", () => {
        render(<PrimaryCareCorrection documentId={"doc-1"} editor={editor} />);
        const submit = screen.getByRole("button", { name: "primary_care.sign_addendum" }) as HTMLButtonElement;
        expect(submit.disabled).toBe(true);

        fireEvent.change(fact("referral").getByLabelText("primary_care.referral.category"), { target: { value: "specialist" } });
        fireEvent.change(fact("referral").getByLabelText("primary_care.referral.service"), { target: { value: "Internal medicine" } });
        fireEvent.change(fact("referral").getByLabelText("primary_care.referral.planned_from"), { target: { value: "2026-03-07" } });
        fireEvent.change(fact("referral").getByLabelText("primary_care.referral.reason"), { target: { value: "Persistent fever" } });
        fireEvent.change(screen.getByLabelText("shared.reason"), { target: { value: "Referral added" } });
        fireEvent.click(submit);

        expect(router.post).toHaveBeenCalledWith("clinicaldocumentation.amend", expect.objectContaining({
            reason: "Referral added",
            payload: {
                facts: {
                    referral: {
                        applicability: "applicable",
                        value: { category: "specialist", service: { display: "Internal medicine" }, planned_from: "2026-03-07", reason: "Persistent fever" },
                        note: null,
                    },
                },
            },
        }), expect.anything());
    });

    it("never sends an emptied signed value, which only marking it inapplicable withdraws", () => {
        const signed: PrimaryCareEditorProps = {
            facts: [
                { ...blank, fact: "concern", type: "text", required: true, value: "Fever" },
                { ...blank, fact: "body_temperature", type: "quantity", required: false, unit: "Cel", value: 38.4, observed_at: "2026-03-05T09:45:00+00:00" },
            ],
        };
        render(<PrimaryCareCorrection documentId={"doc-1"} editor={signed} />);
        const submit = screen.getByRole("button", { name: "primary_care.sign_addendum" }) as HTMLButtonElement;

        fireEvent.change(fact("concern").getByRole("textbox", { name: "primary_care.fact.concern" }), { target: { value: "" } });
        fireEvent.change(fact("body_temperature").getByRole("spinbutton"), { target: { value: "" } });
        expect(fact("concern").getByText("primary_care.value_stands_required")).toBeTruthy();
        expect(fact("body_temperature").getByText("primary_care.value_stands")).toBeTruthy();
        expect(submit.disabled).toBe(true);

        fireEvent.change(fact("body_temperature").getByRole("combobox"), { target: { value: "inapplicable" } });
        fireEvent.change(screen.getByLabelText("shared.reason"), { target: { value: "Not measured" } });
        fireEvent.click(submit);

        expect(router.post).toHaveBeenCalledWith("clinicaldocumentation.amend", expect.objectContaining({
            payload: { facts: { body_temperature: { applicability: "inapplicable", value: null, unit: "Cel", note: null } } },
        }), expect.anything());
    });

    it("offers no correction for an entry with no value unless it marks the fact inapplicable", () => {
        const signed: PrimaryCareEditorProps = {
            facts: [
                { ...blank, fact: "body_temperature", type: "quantity", required: false, unit: "Cel" },
                { ...blank, fact: "referral", type: "referral", required: false, applicability: "inapplicable" },
            ],
        };
        render(<PrimaryCareCorrection documentId={"doc-1"} editor={signed} />);
        const submit = screen.getByRole("button", { name: "primary_care.sign_addendum" }) as HTMLButtonElement;

        fireEvent.change(fact("referral").getByRole("combobox", { name: "primary_care.fact.referral primary_care.applicability" }), { target: { value: "applicable" } });
        fireEvent.change(fact("referral").getByLabelText("primary_care.fact.referral primary_care.note"), { target: { value: "Reconsidering" } });
        fireEvent.change(fact("body_temperature").getByLabelText("primary_care.fact.body_temperature primary_care.note"), { target: { value: "No thermometer" } });
        expect(submit.disabled).toBe(true);
    });
});
