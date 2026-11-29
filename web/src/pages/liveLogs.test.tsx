// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import { getState } from "../api/store";
import type { LogEntry } from "../api/types";
import { LogSearch } from "../features/LogSearch";
import { panelApi, reset, signedIn, website, type PanelApi } from "../test/panelApi";
import { ServersPage } from "./ServersPage";

afterEach(() => {
  cleanup();
  reset();
  vi.useRealTimers();
});

const T0 = Date.UTC(2026, 10, 14, 10, 0);
const iso = (ms: number) => new Date(ms).toISOString();

/** A request of the access log at a time, in milliseconds. */
function request(ms: number, uri = `/p${ms}`): LogEntry {
  return {
    at: iso(ms), source: "access", text: "",
    access: { client: "203.0.113.7", method: "GET", host: "shop.example.com", uri, proto: "HTTP/2.0", status: 200, sizeBytes: 900, durationMs: 3, userAgent: "", referer: "" },
  };
}

/**
 * A fake logs route. It searches "log" (the newest entry first) as the agent does, with "from"
 * and "limit". "fail" gives an error answer.
 */
function logsRoute(api: PanelApi, base: string) {
  const route = { log: [] as LogEntry[], paths: [] as string[], fail: null as null | [number, unknown] };
  api.on(`GET ${base}?*`, (_body, path) => {
    route.paths.push(path);
    if (route.fail) return route.fail;
    const p = new URLSearchParams(path.split("?")[1]);
    const from = p.get("from");
    const limit = Number(p.get("limit") ?? 100);
    const found = route.log.filter((e) => !from || Date.parse(e.at) >= Date.parse(from));
    return { entries: found.slice(0, limit), next: found.length > limit ? "next" : null, summary: null };
  });
  return route;
}

/** Runs the timers for a time, and the answers of the API that they start. */
async function tick(ms = 0) {
  await act(async () => { await vi.advanceTimersByTimeAsync(ms); });
}

/** Sets the visibility of the page, as a browser does when the user changes the tab. */
function visibility(state: "visible" | "hidden") {
  Object.defineProperty(document, "visibilityState", { configurable: true, get: () => state });
  act(() => { document.dispatchEvent(new Event("visibilitychange")); });
}

const rows = () => screen.getByLabelText("Log lines").querySelectorAll(".log-row");
const liveSwitch = () => screen.getByRole("switch", { name: "Live view" });
const state = () => document.querySelector(".log-live-state")?.textContent;

describe("the live view of the logs", () => {
  let api: PanelApi;
  let route: ReturnType<typeof logsRoute>;

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "setInterval", "clearInterval", "Date"] });
    vi.setSystemTime(T0);
    visibility("visible");
    api = panelApi("owner");
    route = logsRoute(api, "/websites/w1/logs");
    // 60 requests, one each second, the newest at T0.
    route.log = Array.from({ length: 60 }, (_, i) => request(T0 - i * 1000));
  });

  /** Shows the search, and turns on the live view. */
  async function startLive() {
    const view = render(<LogSearch target={{ websiteId: "w1" }} name="shop" />);
    await tick();
    expect(rows()).toHaveLength(50);
    fireEvent.click(liveSwitch());
    await tick();
    return view;
  }

  /** Adds requests that are newer than all others, the newest first. */
  const arrive = (...entries: LogEntry[]) => { route.log = [...entries, ...route.log]; };

  it("starts with the newest page, and asks for the entries after the newest entry", async () => {
    await startLive();
    expect(route.paths).toEqual(["/websites/w1/logs?limit=50&summary=1", "/websites/w1/logs?limit=50"]);
    expect(liveSwitch().getAttribute("aria-checked")).toBe("true");
    expect(screen.queryByRole("button", { name: "Load older entries" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Refresh" })).toBeNull();
    expect((screen.getByLabelText("Time") as HTMLSelectElement).disabled).toBe(true);
    expect(state()).toBe("Live. New entries come in at the top.");
    expect(screen.getByLabelText("Log lines").getAttribute("aria-live")).toBe("off");

    arrive(request(T0 + 2000, "/new-2"), request(T0 + 1000, "/new-1"));
    await tick(3000);
    // One second before the newest entry: the entry at T0 comes again, and the view removes it.
    expect(route.paths.at(-1)).toBe(`/websites/w1/logs?from=${encodeURIComponent(iso(T0 - 1000))}&limit=500`);
    expect(rows()).toHaveLength(52);
    expect(rows()[0].textContent).toContain("/new-2");
    expect(rows()[1].textContent).toContain("/new-1");
    expect(rows()[2].textContent).toContain(`/p${T0}`);

    await tick(3000);
    expect(route.paths.at(-1)).toBe(`/websites/w1/logs?from=${encodeURIComponent(iso(T0 + 1000))}&limit=500`);
    expect(rows()).toHaveLength(52);
  });

  it("removes duplicates, also an entry that comes late in the overlap", async () => {
    await startLive();
    // The same request again, a line of the container with the same time, and a late request.
    const line: LogEntry = { at: iso(T0), source: "error", text: "PHP Warning", access: null };
    arrive(request(T0), line, request(T0 - 500, "/late"));
    await tick(3000);
    expect(rows()).toHaveLength(52);
    // A new entry of the same time comes before the entry that the view has.
    expect(rows()[0].textContent).toContain("PHP Warning");
    expect(rows()[1].textContent).toContain(`/p${T0}`);
    expect(rows()[2].textContent).toContain("/late");
    expect(rows()[3].textContent).toContain(`/p${T0 - 1000}`);
  });

  it("keeps at most 500 rows, and says so", async () => {
    await startLive();
    arrive(...Array.from({ length: 480 }, (_, i) => request(T0 + (480 - i) * 10)));
    await tick(3000);
    expect(rows()).toHaveLength(500);
    expect(screen.getByText("The live view keeps only the newest 500 entries. It removed 30 older entries.")).toBeTruthy();
    expect(rows()[499].textContent).toContain(`/p${T0 - 19_000}`);
  });

  it("pauses while the page is hidden, and asks again at once when it is visible", async () => {
    await startLive();
    visibility("hidden");
    expect(state()).toBe("Paused. The page is not visible.");
    const sent = route.paths.length;
    await tick(30_000);
    expect(route.paths).toHaveLength(sent);

    arrive(request(T0 + 1000, "/back"));
    visibility("visible");
    await tick();
    expect(route.paths).toHaveLength(sent + 1);
    expect(rows()[0].textContent).toContain("/back");
    expect(state()).toBe("Live. New entries come in at the top.");
  });

  it("pauses when the list scrolls down, counts the new entries, and resumes", async () => {
    await startLive();
    const view = screen.getByLabelText("Log lines");
    view.scrollTop = 300;
    fireEvent.scroll(view);
    expect(state()).toBe("Paused because you scrolled down.");

    arrive(request(T0 + 2000, "/new-2"), request(T0 + 1000, "/new-1"));
    await tick(3000);
    expect(rows()).toHaveLength(50);
    expect(rows()[0].textContent).toContain(`/p${T0}`);
    expect(state()).toBe("Paused because you scrolled down. 2 new entries.");

    // The waiting entries count for "from" too.
    await tick(3000);
    expect(route.paths.at(-1)).toContain(`from=${encodeURIComponent(iso(T0 + 1000))}`);

    fireEvent.click(screen.getByRole("button", { name: "Resume" }));
    expect(view.scrollTop).toBe(0);
    expect(rows()).toHaveLength(52);
    expect(rows()[0].textContent).toContain("/new-2");
    expect(state()).toBe("Live. New entries come in at the top.");

    // Back at the top of the list, the view goes on with no click.
    view.scrollTop = 300;
    fireEvent.scroll(view);
    arrive(request(T0 + 3000, "/new-3"));
    await tick(3000);
    expect(rows()[0].textContent).toContain("/new-2");
    view.scrollTop = 0;
    fireEvent.scroll(view);
    expect(rows()[0].textContent).toContain("/new-3");
  });

  it("pauses and resumes with the button", async () => {
    await startLive();
    fireEvent.click(screen.getByRole("button", { name: "Pause" }));
    expect(state()).toBe("Paused.");
    arrive(request(T0 + 1000, "/new-1"));
    await tick(3000);
    expect(state()).toBe("Paused. 1 new entry.");
    expect(rows()).toHaveLength(50);
    fireEvent.click(screen.getByRole("button", { name: "Resume" }));
    expect(rows()).toHaveLength(51);
    expect(screen.getByRole("button", { name: "Pause" })).toBeTruthy();
  });

  it("waits longer after each failed request, keeps the rows, and goes on when the API answers", async () => {
    await startLive();
    const sent = () => route.paths.length - 2;
    route.fail = [500, { message: "The agent of the server does not answer." }];
    await tick(3000);
    expect(sent()).toBe(1);
    expect(screen.getByRole("alert").textContent).toContain("The agent of the server does not answer.");
    expect(rows()).toHaveLength(50);
    expect(state()).toBe("The panel tries again in 3 seconds.");

    await tick(2999);
    expect(sent()).toBe(1);
    await tick(1);
    expect(sent()).toBe(2);
    expect(state()).toBe("The panel tries again in 6 seconds.");

    // Too many requests: the view waits in the same way.
    route.fail = [429, { message: "Too Many Attempts." }];
    await tick(6000);
    expect(sent()).toBe(3);
    expect(screen.getByRole("alert").textContent).toContain("Too Many Attempts.");
    expect(state()).toBe("The panel tries again in 12 seconds.");
    await tick(12_000);
    expect(state()).toBe("The panel tries again in 24 seconds.");
    await tick(24_000);
    expect(state()).toBe("The panel tries again in 30 seconds.");
    await tick(30_000);
    expect(sent()).toBe(6);
    expect(state()).toBe("The panel tries again in 30 seconds.");

    route.fail = null;
    arrive(request(T0 + 1000, "/after"));
    await tick(30_000);
    expect(screen.queryByRole("alert")).toBeNull();
    expect(rows()).toHaveLength(51);
    expect(state()).toBe("Live. New entries come in at the top.");
    await tick(3000);
    expect(sent()).toBe(8);
  });

  it("sends no request after the unmount, and ignores the answer of an open request", async () => {
    const view = await startLive();
    let answer: (r: Response) => void = () => undefined;
    const open = vi.fn(() => new Promise<Response>((resolve) => { answer = resolve; }));
    vi.stubGlobal("fetch", open);
    await tick(3000);
    expect(open).toHaveBeenCalledTimes(1);
    const errors = vi.spyOn(console, "error");
    view.unmount();
    answer(new Response(JSON.stringify({ entries: [request(T0 + 1000)], next: null, summary: null })));
    await tick(60_000);
    expect(open).toHaveBeenCalledTimes(1);
    expect(errors).not.toHaveBeenCalled();
  });

  it("starts again with the new filter, and goes back to the search when it is off", async () => {
    await startLive();
    fireEvent.click(screen.getByRole("button", { name: "4xx" }));
    await tick();
    expect(route.paths.at(-1)).toBe("/websites/w1/logs?status=4xx&limit=50");
    await tick(3000);
    expect(route.paths.at(-1)).toBe(`/websites/w1/logs?status=4xx&from=${encodeURIComponent(iso(T0 - 1000))}&limit=500`);
    const sent = route.paths.length;

    fireEvent.click(liveSwitch());
    await tick();
    expect(route.paths.slice(sent)).toEqual(["/websites/w1/logs?status=4xx&limit=50&summary=1"]);
    expect(screen.getByRole("button", { name: "Load older entries" })).toBeTruthy();
    expect((screen.getByLabelText("Time") as HTMLSelectElement).disabled).toBe(false);
    expect(document.querySelector(".log-live")).toBeNull();
    await tick(10_000);
    expect(route.paths).toHaveLength(sent + 1);
  });

  it("uses no time range", async () => {
    render(<LogSearch target={{ websiteId: "w1" }} name="shop" />);
    await tick();
    fireEvent.change(screen.getByLabelText("Time"), { target: { value: "15m" } });
    await tick();
    expect(route.paths.at(-1)).toBe(`/websites/w1/logs?from=${encodeURIComponent(iso(T0 - 15 * 60_000))}&limit=50&summary=1`);
    fireEvent.click(liveSwitch());
    await tick();
    expect(route.paths.at(-1)).toBe("/websites/w1/logs?limit=50");
  });
});

describe("the live switch on the pages", () => {
  it("is on the Logs tab of a website, with a sentence in the help text", async () => {
    const api = await signedIn("owner");
    const id = website("shop.acme.example.com").id;
    const route = logsRoute(api, `/websites/${id}/logs`);
    route.log = [request(Date.now() - 1000, "/products")];
    render(<MemoryRouter initialEntries={[`/websites/${id}/logs`]}><App /></MemoryRouter>);
    fireEvent.click(await screen.findByRole("switch", { name: "Live view" }));
    await waitFor(() => expect(route.paths.at(-1)).toBe(`/websites/${id}/logs?limit=50`));
    expect(await screen.findByText("Live. New entries come in at the top.")).toBeTruthy();
    expect(screen.getByText(/When Live is on, the panel adds new entries at the top every 3 seconds\./)).toBeTruthy();
  });

  it("is in the access log of a server", async () => {
    const api = await signedIn("administrator");
    const id = getState().servers.find((s) => s.name === "web-1")!.id;
    const route = logsRoute(api, `/servers/${id}/access-log`);
    route.log = [request(Date.now() - 1000, "/api/v1/me")];
    render(<MemoryRouter initialEntries={[`/servers/${id}`]}><Routes><Route path="/servers/:id" element={<ServersPage />} /></Routes></MemoryRouter>);
    fireEvent.click(screen.getByRole("button", { name: "Show the access log" }));
    fireEvent.click(await screen.findByRole("switch", { name: "Live view" }));
    await waitFor(() => expect(route.paths.at(-1)).toBe(`/servers/${id}/access-log?limit=50`));
    expect(await screen.findByText("Live. New entries come in at the top.")).toBeTruthy();
  });
});
