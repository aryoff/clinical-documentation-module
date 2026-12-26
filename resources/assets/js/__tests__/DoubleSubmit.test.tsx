import React from "react";
import { act, fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import en from "../../../../lang/en/ui.json";
import Edit from "../Pages/Edit";
import EvidenceCreate from "../Pages/PresentedExternalEvidence/Create";
import Destructions from "../Pages/Retention/Destructions";
import RetentionIndex from "../Pages/Retention/Index";
import Show from "../Pages/Show";

vi.mock("@/hooks/useModuleT", async () =>
  (await import("@/__tests__/support/mockModuleT")).mockModuleT(
    "ClinicalDocumentation",
  ),
);
vi.mock("@/Layouts/AuthenticatedLayout/AuthenticatedLayout", () => ({
  default: ({ children }: React.PropsWithChildren) => <>{children}</>,
}));
vi.mock("@/Layouts/AuthenticatedLayout/Components/Content", () => ({
  default: ({
    actionBar,
    children,
  }: React.PropsWithChildren<{ actionBar?: React.ReactNode }>) => (
    <main>
      {actionBar}
      {children}
    </main>
  ),
}));
vi.mock("../Components/ExpandActionBarWhenReady", () => ({
  default: () => null,
}));
vi.mock("@/Components/ActionBar", () => ({
  useActionBar: () => ({ setExpandedWidth: () => {} }),
  default: () => null,
}));

type Visit = { onStart?: () => void; onFinish?: (visit: object) => void };
/** Every send, whichever way it left: the URL, the data and the visit. */
const sent = vi.hoisted(() => [] as { url: string; data: any; visit: any }[]);
vi.mock("@inertiajs/react", async () => {
  const { useRef, useState } = await import("react");
  const post = (url: string, data: unknown, visit?: Visit) => {
    sent.push({ url, data, visit });
    visit?.onStart?.();
  };

  return {
    Head: () => null,
    Link: ({ children }: React.PropsWithChildren) => <a>{children}</a>,
    router: { post, get: vi.fn() },
    /** Stateful where it matters: `processing` turns on once the form is sent, as the real one does. */
    useForm: (initial: object = {}) => {
      const [processing, setProcessing] = useState(false);
      const shape = useRef((data: object): unknown => data);
      const submit = (url: string, visit?: object) => {
        sent.push({ url, data: shape.current(initial), visit });
        setProcessing(true);
      };

      return {
        data: initial,
        errors: {},
        processing,
        setData: vi.fn(),
        reset: vi.fn(),
        transform: (callback: (data: object) => unknown) =>
          (shape.current = callback),
        post: submit,
        put: submit,
        patch: submit,
      };
    },
  };
});

beforeEach(() => {
  sent.length = 0;
  vi.stubGlobal("route", (name?: string, id?: unknown) =>
    name ? `/${name}/${String(id)}` : { has: () => true },
  );
});

const document_ = {
  id: "d1",
  document_id: "d1",
  payload: {},
  encountered_at: "2026-01-01T00:00:00Z",
  registration_id: "r1",
};
const byId = (id: string) => document.getElementById(id) as HTMLButtonElement;
const named = (name: string) =>
  screen.getByRole("button", { name }) as HTMLButtonElement;

/** Presses twice and checks one send and a disabled trigger. */
const pressTwice = (trigger: HTMLButtonElement) => {
  fireEvent.click(trigger);
  fireEvent.click(trigger);
  expect(sent).toHaveLength(1);
  expect(trigger.disabled).toBe(true);
};

describe("draft editing", () => {
  const evidence = {
    id: "e1",
    claim: "x",
    can_open_file: false,
    original_filename: null,
    presented_by_name: "n",
    presented_at: "2026-01-01",
  };
  const renderEdit = (staged: object[], reviewed: object[]) => {
    const Page = Edit as unknown as React.ComponentType<any> & {
      layout: (page: React.ReactElement) => React.ReactElement;
    };
    render(
      Page.layout(
        <Page
          document={document_}
          presentedExternalEvidence={staged}
          reviewedExternalEvidence={reviewed}
        />,
      ),
    );
  };

  it("disables every evidence decision on the document while one is in flight", () => {
    renderEdit([evidence], [{ ...evidence, id: "e2", incorporated: false }]);
    const review = named(en["edit.review_for_authoring"]);
    const incorporate = byId("record-external-evidence-incorporation-e2");

    fireEvent.click(review);

    expect(incorporate.disabled).toBe(true);
    fireEvent.click(incorporate);
    expect(sent).toHaveLength(1);
    act(() => sent[0].visit.onFinish({}));
    expect(incorporate.disabled).toBe(false);
    expect(review.disabled).toBe(false);
  });

  it.each([
    [
      "sign",
      [],
      [],
      () => named(en["edit.sign_and_lock"]),
      "/clinicaldocumentation.submit/d1",
    ],
    [
      "review",
      [evidence],
      [],
      () => named(en["edit.review_for_authoring"]),
      "/clinicaldocumentation.presented-external-evidence.review/e1",
    ],
    [
      "incorporate",
      [],
      [{ ...evidence, incorporated: false }],
      () => byId("record-external-evidence-incorporation-e1"),
      "/clinicaldocumentation.presented-external-evidence.incorporate/e1",
    ],
  ])(
    "sends %s once until it finishes",
    (_name, staged, reviewed, trigger, url) => {
      renderEdit(staged, reviewed);
      const button = trigger();

      pressTwice(button);
      expect(sent[0].url).toBe(url);
      act(() => sent[0].visit.onFinish({}));
      expect(button.disabled).toBe(false);
    },
  );
});

describe("signed document", () => {
  const renderShow = () => {
    const Page = Show as unknown as React.ComponentType<any> & {
      layout: (page: React.ReactElement) => React.ReactElement;
    };
    const props = {
      document: {
        ...document_,
        payload: {},
        status: "signed",
        type: "note",
        addenda: [],
      },
      immutabilityNotice: null,
      canArchive: true,
      canAssertDiagnosis: true,
      diagnoses: { current: [], lineages: [], patient_id: "p1" },
    };
    render(Page.layout(<Page {...props} />));
  };

  it("requests archive once", () => {
    renderShow();
    pressTwice(named(en["show.request_archive"]));
    expect(sent[0].url).toBe("/clinicaldocumentation.archive/d1");
  });

  it("asserts a diagnosis once, with what was typed", () => {
    renderShow();
    fireEvent.change(byId("diagnosis_code"), { target: { value: "J02.9" } });
    fireEvent.change(byId("diagnosis_display"), {
      target: { value: "Pharyngitis" },
    });

    pressTwice(byId("record_diagnosis"));

    expect(sent[0].url).toBe("/clinicaldocumentation.diagnoses.assert/d1");
    expect(sent[0].data).toEqual({
      coding_system: "ICD-10",
      code: "J02.9",
      display: "Pharyngitis",
      assertion_type: "initial",
      note: null,
      supersedes_assertion_id: null,
    });
  });

  it("records an addendum once", () => {
    renderShow();
    fireEvent.change(byId("reason"), { target: { value: "typo" } });

    pressTwice(named(en["show.record_signed_addendum"]));

    expect(sent[0].url).toBe("/clinicaldocumentation.amend/d1");
    expect(sent[0].data).toMatchObject({ reason: "typo", payload: {} });
  });
});

it("stages external evidence once, as form data", () => {
  render(<EvidenceCreate registrationId="r1" evidence={[]} />);
  fireEvent.change(byId("claim"), { target: { value: "allergy" } });
  const submit = byId("stage-external-evidence");
  const form = submit.closest("form")!;

  act(() => {
    fireEvent.submit(form);
  });

  expect(submit.disabled).toBe(true);
  fireEvent.click(submit);
  expect(sent).toHaveLength(1);
  expect((sent[0].data as FormData).get("claim")).toBe("allergy");
  expect((sent[0].data as FormData).get("registration_id")).toBe("r1");
});

it("lifts a retention hold once, with its reason", () => {
  const holds = [
    {
      id: "h1",
      patient_id: "p1",
      reason: "court",
      placed_by_name: "n",
      placed_at: "2026-01-01",
      lifted_at: null,
    },
  ];
  render(
    <RetentionIndex
      {...({
        schedules: [],
        holds,
        floor_years: 5,
        destruction_enabled: true,
      } as any)}
    />,
  );
  fireEvent.change(screen.getByLabelText(en["retention.lift_reason"]), {
    target: { value: "closed" },
  });

  pressTwice(byId("lift-hold-h1"));

  expect(sent[0].url).toBe("/clinicaldocumentation.retention.holds.lift/h1");
  expect(sent[0].data).toEqual({ reason: "closed" });
});

it("resumes a destruction once", () => {
  const destructions = [
    {
      id: "x1",
      patient_id: "p1",
      status: "partial",
      reason: "r",
      started_at: "2026-01-01",
      items: [],
    },
  ];
  render(
    <Destructions {...({ destructions, destruction_enabled: true } as any)} />,
  );

  pressTwice(byId("resume-x1"));

  expect(sent[0].url).toBe(
    "/clinicaldocumentation.retention.destruction.resume/x1",
  );
  expect(sent[0].visit.preserveScroll).toBe(true);
});
