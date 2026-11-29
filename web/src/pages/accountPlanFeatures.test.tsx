import { cleanup, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { signIn } from "../api/store";
import { EMAIL, fixture, panelApi, reset } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

describe("the features of the plan on the account page", () => {
  it("shows each switch of the plan of the owner", async () => {
    const api = panelApi("owner");
    const account = fixture<{ plan: { features: Record<string, boolean | number>; limits: Record<string, number> } }>("owner", "GET /account").body;
    api.on("GET /account", () => ({ ...account, plan: { ...account.plan, features: { ...account.plan.features, terminal: false }, limits: { ...account.plan.limits, diskIops: 600 } } }));
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/account"]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "Features of the plan" })).closest(".card") as HTMLElement;
    const row = (label: string) => within(card).getByText(label).closest("tr") as HTMLElement;
    expect(within(row("Web terminal and commands")).getByText("Not included")).toBeTruthy();
    expect(within(row("Git deploys")).getByText("Included")).toBeTruthy();
    expect(screen.getByText("600 each second")).toBeTruthy();
  });
});
