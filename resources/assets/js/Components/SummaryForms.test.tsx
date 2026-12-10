import { fireEvent, render, screen, within } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { router } from "@inertiajs/react";
import { SummaryCorrection, SummaryDraft } from "./SummaryForms";

vi.mock("@inertiajs/react", () => ({ router: { put: vi.fn(), post: vi.fn() } }));
vi.mock("@/hooks/useModuleT", () => ({ useModuleT: () => ({ t: (key: string) => key }) }));

const editor = {
    sections: [
        {
            section: "anamnesis", required: true, applicability: "applicable", references: [], note: null,
            options: [{ kind: "clinical_document", id: "soap-1", label: "soap", committed_at: null }],
            stale: [], withheld: false,
        },
        { section: "procedures", required: false, applicability: "applicable", references: [], note: null, options: [], stale: [], withheld: false },
    ],
};
const document = { id: "doc-1", payload: { sections: {} }, encountered_at: "2026-03-05T10:00:00+00:00" };

const anamnesis = () => within(screen.getByTestId("summary-section-anamnesis"));
const procedures = () => within(screen.getByTestId("summary-section-procedures"));

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal("route", (name?: string) => name ?? { has: () => true });
});

describe("Resume Medis forms", () => {
    it("tells missing evidence from an inapplicable section and saves the cited versions before signing", () => {
        render(<SummaryDraft document={document} editor={editor} />);
        expect(anamnesis().getByText("summary.evidence_missing")).toBeTruthy();
        expect(anamnesis().queryByRole("combobox")).toBeNull();

        fireEvent.click(anamnesis().getByRole("checkbox"));
        fireEvent.change(procedures().getByRole("combobox"), { target: { value: "inapplicable" } });
        expect(anamnesis().queryByText("summary.evidence_missing")).toBeNull();
        expect(procedures().queryByText("summary.evidence_missing")).toBeNull();
        expect((screen.getByRole("button", { name: "summary.sign" }) as HTMLButtonElement).disabled).toBe(true);

        fireEvent.click(screen.getByRole("button", { name: "summary.save_draft" }));
        expect(router.put).toHaveBeenCalledWith("clinicaldocumentation.update", {
            payload: {
                sections: {
                    anamnesis: { applicability: "applicable", references: [{ kind: "clinical_document", id: "soap-1" }], note: null },
                    procedures: { applicability: "inapplicable", references: [], note: null },
                },
            },
            encountered_at: "2026-03-05T10:00:00.000Z",
        }, expect.anything());
    });

    it("sends one signature while the first is still being processed", () => {
        vi.mocked(router.post).mockImplementation(((_url: string, _data: unknown, options?: { onStart?: (visit: never) => void }) => options?.onStart?.(undefined as never)) as typeof router.post);
        render(<SummaryDraft document={document} editor={editor} />);
        const sign = screen.getByRole("button", { name: "summary.sign" }) as HTMLButtonElement;
        fireEvent.click(sign);
        fireEvent.click(sign);

        expect(sign.disabled).toBe(true);
        expect(router.post).toHaveBeenCalledTimes(1);
    });

    it("shows a reference that can no longer be cited, says why, and lets the author remove it", () => {
        const stale = { kind: "diagnostic_result_evidence", id: "result-1" };
        render(<SummaryDraft document={document} editor={{ sections: [{ ...editor.sections[1], references: [stale], stale: [stale], withheld: true }, editor.sections[0]] }} />);
        expect(procedures().getByText("summary.withheld")).toBeTruthy();
        expect(procedures().getByText("summary.kind.diagnostic_result_evidence · summary.stale")).toBeTruthy();

        fireEvent.click(procedures().getByRole("checkbox"));
        expect(procedures().queryByRole("checkbox")).toBeNull();
        fireEvent.click(screen.getByRole("button", { name: "summary.save_draft" }));
        expect(router.put).toHaveBeenCalledWith("clinicaldocumentation.update", expect.objectContaining({
            payload: { sections: expect.objectContaining({ procedures: { applicability: "applicable", references: [], note: null } }) },
        }), expect.anything());
    });

    it("signs an addendum restating only the sections that changed", () => {
        render(<SummaryCorrection documentId={"doc-1"} editor={editor} />);
        fireEvent.click(anamnesis().getByRole("checkbox"));
        fireEvent.change(screen.getByLabelText("shared.reason"), { target: { value: "Added" } });
        fireEvent.click(screen.getByRole("button", { name: "summary.sign_addendum" }));

        expect(router.post).toHaveBeenCalledWith("clinicaldocumentation.amend", expect.objectContaining({
            reason: "Added",
            payload: { sections: { anamnesis: { applicability: "applicable", references: [{ kind: "clinical_document", id: "soap-1" }], note: null } } },
        }), expect.anything());
    });
});
