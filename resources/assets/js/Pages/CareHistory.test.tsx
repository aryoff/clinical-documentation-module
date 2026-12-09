import { act, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import CareHistory, { STATE_POLL_MS } from "./CareHistory";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    router: { post: vi.fn(), reload: vi.fn() },
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock("@/hooks/useModuleT", () => ({ useModuleT: () => ({ t: (key: string) => key }) }));
vi.mock("@/Layouts/AuthenticatedLayout/AuthenticatedLayout", () => ({ default: () => null }));
vi.mock("@/Layouts/AuthenticatedLayout/Components/Content", () => ({ default: () => null }));

const URL_ = "https://icare.example.test/history?token=secret";
const session = (minutes = 30) => ({
    session_id: "session-1",
    registration_id: "registration-1",
    episode_reference_id: "episode-1",
    expires_at: new Date(Date.now() + minutes * 60_000).toISOString(),
});
const consent = { consent_id: "consent-1", recorded_at: "2026-12-09T00:00:00Z" };
const get = vi.fn();
const post = vi.fn();

const open = async () => {
    await act(async () => {
        fireEvent.click(screen.getByText("care_history.open_viewer"));
    });
};
const tick = async (ms: number) => {
    await act(async () => {
        await vi.advanceTimersByTimeAsync(ms);
    });
};
const frame = () => screen.queryByTitle("care_history.viewer_title");

describe("care history viewer", () => {
    beforeEach(() => {
        vi.useFakeTimers();
        get.mockReset().mockResolvedValue({ data: { viewer_permitted: true, reason: null } });
        post.mockReset().mockResolvedValue({ data: { outcome: "ready", url: URL_, expires_at: null } });
        vi.stubGlobal("route", Object.assign((name: string) => name, { has: () => true }));
        window.route = globalThis.route;
        window.axios = { get, post } as unknown as typeof window.axios;
    });
    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it("renders the provider viewer after a ready launch", async () => {
        render(<CareHistory handoffId={"handoff-1"} session={session()} consent={consent} />);
        await open();

        expect(frame()).toHaveAttribute("src", URL_);
    });

    it("closes when the session authority no longer permits it", async () => {
        render(<CareHistory handoffId={"handoff-1"} session={session()} consent={consent} />);
        await open();
        get.mockResolvedValue({ data: { viewer_permitted: false, reason: "consent_withdrawn" } });
        await tick(STATE_POLL_MS);

        expect(frame()).toBeNull();
        expect(screen.getByTestId("care-history-notice")).toHaveTextContent("care_history.reason.consent_withdrawn");
    });

    it("closes when the application cannot be reached, as after signing out", async () => {
        render(<CareHistory handoffId={"handoff-1"} session={session()} consent={consent} />);
        await open();
        get.mockRejectedValue(new Error("401"));
        await tick(STATE_POLL_MS);

        expect(frame()).toBeNull();
    });

    it("closes when the session ends, without waiting to be told", async () => {
        render(<CareHistory handoffId={"handoff-1"} session={session(0.05)} consent={consent} />);
        await open();
        await tick(4_000);

        expect(frame()).toBeNull();
    });

    it("offers no launch without consent", () => {
        render(<CareHistory handoffId={"handoff-1"} session={session()} consent={null} />);

        expect(screen.queryByText("care_history.open_viewer")).toBeNull();
    });
});
