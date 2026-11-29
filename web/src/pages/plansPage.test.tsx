import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState } from "../api/store";
import { GB } from "../lib/format";
import { reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(): Promise<PanelApi> {
  const api = await signedIn("administrator");
  render(<MemoryRouter initialEntries={["/plans"]}><App /></MemoryRouter>);
  return api;
}

const FEATURES = [
  { key: "example_switch", kind: "switch", label: "Example switch", description: "A switch for the test.", default: false },
  { key: "example_bytes", kind: "limit", label: "Example storage", description: "A limit in bytes for the test.", default: 0, unit: "bytes", max: 1000 * GB },
];

describe("the features of a plan", () => {
  it("shows no features section when the panel has no features", async () => {
    const api = await open();
    api.on("GET /plan-features", () => ({ data: [] }));
    const row = within(screen.getByRole("main")).getByText("Starter").closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    await waitFor(() => expect(within(dialog).getByText("PHP extensions that owners can turn on")).toBeTruthy());
    expect(within(dialog).queryByText("Features")).toBeNull();
  });

  it("saves the switches and the limits of the features", async () => {
    const api = await open();
    api.on("GET /plan-features", () => ({ data: FEATURES }));
    const starter = getState().plans.find((p) => p.name === "Starter")!;
    api.on("PATCH /plans/*", () => ({ plan: starter }));
    const row = within(screen.getByRole("main")).getByText("Starter").closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(await within(dialog).findByRole("checkbox", { name: /^Example switch/ }));
    fireEvent.change(within(dialog).getByLabelText("Example storage (GB)"), { target: { value: "5" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save plan" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "PATCH")).toBe(true));
    const change = api.changes.find((c) => c.method === "PATCH")!;
    expect(change.path).toBe(`/plans/${starter.id}`);
    // The form also keeps the values of the plan for the features of the panel.
    expect((change.body as { features: unknown }).features).toMatchObject({ example_switch: true, example_bytes: 5 * GB });
  });
});
