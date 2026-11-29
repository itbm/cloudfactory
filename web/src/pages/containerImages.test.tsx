import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { ContainerImage } from "../api/containerImages";
import { signIn } from "../api/store";
import type { Role } from "../api/types";
import { EMAIL, fixture, panelApi, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role, path = "/container-images"): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={[path]}><App /></MemoryRouter>);
  return api;
}

const images = (role: Role = "owner") => fixture<{ data: ContainerImage[] }>(role, "GET /container-images").body.data;
const image = (name: string) => images().find((i) => i.name === name)!;

describe("the container images of the customers", () => {
  it("shows the images of the customer with the digest that the panel pinned", async () => {
    await open("owner");
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Container images");
    const main = screen.getByRole("main");
    const shop = image("Shop API");
    const row = (await within(main).findByText("Shop API")).closest("tr")!;
    expect(row.textContent).toContain(`${shop.reference}:${shop.tag}`);
    expect(row.textContent).toContain(shop.digest.slice(7, 19));
    expect(row.textContent).toContain("Private");
    expect(row.textContent).toContain(`User ${shop.registryUsername}`);
    expect(within(main).getByText("Product docs").closest("tr")!.textContent).toContain("Public");
    // The page never shows a password: the API does not give it.
    expect(main.textContent).not.toContain("demo-registry-token");
  });

  it("adds an image with a sign-in to a private registry", async () => {
    const api = await open("owner");
    api.on("POST /container-images", (body) => [201, { ...image("Shop API"), ...(body as object), id: "new-image" }]);
    fireEvent.click(await screen.findByRole("button", { name: "Add image" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Billing" } });
    fireEvent.change(within(dialog).getByLabelText("Image"), { target: { value: " ghcr.io/acme/billing " } });
    fireEvent.change(within(dialog).getByLabelText("Tag"), { target: { value: "3.1" } });
    fireEvent.change(within(dialog).getByLabelText("HTTP port"), { target: { value: "3000" } });
    fireEvent.change(within(dialog).getByLabelText("Start command (optional)"), { target: { value: 'node "server one.js"' } });
    fireEvent.click(within(dialog).getByRole("checkbox", { name: "The registry needs a sign-in" }));
    fireEvent.change(within(dialog).getByLabelText("User name"), { target: { value: "octocat" } });
    fireEvent.change(within(dialog).getByLabelText("Password or token"), { target: { value: "ghp_x" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add image" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toEqual({
      method: "POST", path: "/container-images", body: {
        customerId: website("acme.example.com").customerId, name: "Billing", reference: "ghcr.io/acme/billing", tag: "3.1",
        containerPort: 3000, command: ["node", "server one.js"], registryUsername: "octocat", registryPassword: "ghp_x",
      },
    });
  });

  it("shows the reason when the registry refuses the image", async () => {
    const api = await open("owner");
    api.on("POST /container-images", () => [422, { message: "The registry refused the sign-in.", errors: { registryPassword: ["The registry refused the sign-in. Check the user name and the password or the token."] } }]);
    fireEvent.click(await screen.findByRole("button", { name: "Add image" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Billing" } });
    fireEvent.change(within(dialog).getByLabelText("Image"), { target: { value: "ghcr.io/acme/billing" } });
    fireEvent.click(within(dialog).getByRole("checkbox", { name: "The registry needs a sign-in" }));
    fireEvent.change(within(dialog).getByLabelText("User name"), { target: { value: "octocat" } });
    fireEvent.change(within(dialog).getByLabelText("Password or token"), { target: { value: "wrong" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add image" }));
    expect(await within(dialog).findByText("The registry refused the sign-in. Check the user name and the password or the token.")).toBeTruthy();
  });

  it("gets the latest digest of the tag and tells how many websites get it", async () => {
    const api = await open("owner");
    const shop = image("Shop API");
    const digest = `sha256:${"ab".repeat(32)}`;
    api.on("PATCH /container-images/*", () => [202, { image: { ...shop, digest }, jobs: [{}, {}] }]);
    const row = (await within(screen.getByRole("main")).findByText("Shop API")).closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Actions for the image Shop API" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Get the latest digest" }));
    expect(await screen.findByRole("status")).toHaveProperty("textContent", `Shop API: the panel pinned the new digest ${"ab".repeat(6)}. 2 websites get it now.`);
    expect(api.changes.find((c) => c.method === "PATCH")).toEqual({ method: "PATCH", path: `/container-images/${shop.id}`, body: { tag: shop.tag } });
  });

  it("shows no form when the plan has no own container images", async () => {
    const api = panelApi("owner");
    api.change<{ canAdd: boolean }>("/container-images", (body) => { body.canAdd = false; });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/container-images"]}><App /></MemoryRouter>);
    expect(await screen.findByText("Your plan does not include own container images. Ask your provider for a plan with them.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Add image" })).toBeNull();
  });

  it("lists the images of the customer in the runtimes of a new website", async () => {
    await open("owner", "/websites/new");
    const group = (await screen.findByText("Own container images")).closest("fieldset")!;
    fireEvent.click(within(group).getByRole("radio", { name: /Shop API/ }));
    expect(within(group).getByRole("radio", { name: /Shop API/ })).toHaveProperty("checked", true);
    // An own image has no signature and no scan. The page does not say that it has.
    expect(screen.getByText(/does not check the signature of an own image/)).toBeTruthy();
    expect(screen.queryByText(/Each image is signed and scanned/)).toBeNull();
  });

  it("shows the own image of a website, and changes to a different image of the customer", async () => {
    const shop = image("Shop API");
    const docs = image("Product docs");
    const api = panelApi("owner");
    api.change<{ data: { name: string; runtime: Record<string, unknown> }[] }>("/websites?perPage=100&page=1", (body) => {
      const w = body.data.find((x) => x.name === "storefront.acme.example.com")!;
      w.runtime = { ...w.runtime, imageId: shop.id, family: "custom", image: `${shop.reference}:${shop.tag}`, digest: shop.digest, ownImage: true };
    });
    await signIn(EMAIL.owner, "password");
    const site = website("storefront.acme.example.com");
    api.on("PUT /websites/*/runtime", () => [202, { website: null, job: { id: "job-1", title: "Change runtime to Product docs", ref: null, action: "SetRuntime", state: "queued", steps: [], step: 0, error: null, websiteId: site.id, serverId: null, createdAt: "2026-11-14T10:00:00+00:00", finishedAt: null } }]);
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "Container image" })).closest("section")!;
    await waitFor(() => expect(card.textContent).toContain(`Shop API · ${shop.reference}:${shop.tag}`));
    expect(card.textContent).toContain(shop.digest.slice(7, 19));
    expect(card.textContent).toContain(`port ${shop.containerPort}`);
    fireEvent.click(within(card).getByRole("radio", { name: /Product docs/ }));
    fireEvent.click(within(card).getByRole("button", { name: "Change image" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PUT", path: `/websites/${site.id}/runtime`, body: { imageId: docs.id } }));
  });
});
