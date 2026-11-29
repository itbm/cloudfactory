// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import { THEME_KEY } from "../lib/theme";
import { brandColours } from "./Brand";
import { EMAIL, fixture, panelApi, reset, signedIn } from "../test/panelApi";
import { signIn } from "../api/store";

afterEach(() => {
  cleanup();
  reset();
  localStorage.clear();
  document.documentElement.removeAttribute("style");
  document.documentElement.removeAttribute("data-theme");
});

const openMenu = () => fireEvent.click(screen.getByRole("button", { name: "User menu" }));
const theme = (name: string) => screen.getByRole("menuitemradio", { name: new RegExp(`^${name}`) });

describe("the user menu", () => {
  it("changes the theme of the user at once and saves it", async () => {
    const api = await signedIn("owner");
    api.on("PATCH /me/interface", (body) => ({ theme: null, locale: null, ...(body as object) }));
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    expect(document.documentElement.dataset.theme).toBe("light");

    openMenu();
    // The brand gives the default theme. The user has no choice, so the panel uses the default.
    expect(theme("System").getAttribute("aria-checked")).toBe("true");
    expect(theme("System").textContent).toContain("(default)");
    expect(document.activeElement).toBe(theme("System"));

    fireEvent.click(theme("Dark"));
    expect(document.documentElement.dataset.theme).toBe("dark");
    expect(api.changes.filter((c) => c.method === "PATCH")).toEqual([{ method: "PATCH", path: "/me/interface", body: { theme: "dark" } }]);
    await waitFor(() => expect(localStorage.getItem(THEME_KEY)).toBe("dark"));
    // The colours of the brand change for the dark theme.
    expect(document.documentElement.style.getPropertyValue("--primary")).toBe(brandColours("#1d5fd6", "dark")["--primary"]);
    expect(theme("Dark").getAttribute("aria-checked")).toBe("true");

    // The default of the brand removes the choice: the user follows the brand again.
    fireEvent.click(theme("System"));
    await waitFor(() => expect(api.changes.filter((c) => c.method === "PATCH").at(-1)?.body).toEqual({ theme: null }));
    expect(theme("System").getAttribute("aria-checked")).toBe("true");
    expect(document.documentElement.dataset.theme).toBe("light");
  });

  it("shows the earlier theme again when the API refuses the change", async () => {
    const api = await signedIn("owner");
    api.on("PATCH /me/interface", () => [422, { message: "Select system, light or dark.", errors: { theme: ["Select system, light or dark."] } }]);
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    openMenu();
    fireEvent.click(theme("Dark"));
    expect(document.documentElement.dataset.theme).toBe("dark");
    await waitFor(() => expect(screen.getByRole("alert").textContent).toBe("Select system, light or dark."));
    expect(document.documentElement.dataset.theme).toBe("light");
    expect(theme("System").getAttribute("aria-checked")).toBe("true");
  });

  it("uses the choice of the user, else the default of the brand", async () => {
    const api = panelApi("owner");
    api.change<Record<string, Record<string, unknown>>>("/me", (me) => { me.brand.theme = "dark"; });
    await signIn("owner@example.com", "password");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    expect(document.documentElement.dataset.theme).toBe("dark");
    openMenu();
    expect(theme("Dark").textContent).toContain("(default)");
    cleanup();
    reset();

    const other = panelApi("owner");
    other.change<Record<string, Record<string, unknown>>>("/me", (me) => { me.brand.theme = "dark"; me.interface.theme = "light"; });
    await signIn("owner@example.com", "password");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    expect(document.documentElement.dataset.theme).toBe("light");
  });

  it("closes with Escape and moves the focus with the arrow keys", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    openMenu();
    const menu = screen.getByRole("menu", { name: "User menu" });
    fireEvent.keyDown(menu, { key: "ArrowDown" });
    expect(document.activeElement).toBe(theme("Light"));
    fireEvent.keyDown(menu, { key: "End" });
    expect(document.activeElement).toBe(screen.getByRole("menuitem", { name: "Sign out" }));
    fireEvent.keyDown(menu, { key: "ArrowDown" });
    expect(document.activeElement).toBe(theme("System"));
    // Escape closes only this menu: on a phone, the main menu stays open.
    const onWindow = vi.fn();
    window.addEventListener("keydown", onWindow);
    fireEvent.keyDown(menu, { key: "Escape" });
    window.removeEventListener("keydown", onWindow);
    expect(onWindow).not.toHaveBeenCalled();
    expect(screen.queryByRole("menu")).toBeNull();
    expect(document.activeElement).toBe(screen.getByRole("button", { name: "User menu" }));
  });

  it("closes when the focus goes out of the menu", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    openMenu();
    const outside = screen.getByRole("link", { name: "My websites" });
    fireEvent.blur(theme("System"), { relatedTarget: outside });
    expect(screen.queryByRole("menu")).toBeNull();
  });

  it("does not offer the themes in a support session", async () => {
    const api = panelApi("owner");
    const owner = fixture<Record<string, unknown>>("owner", "GET /me").body;
    api.on("GET /me", () => ({ ...owner, supportSession: { by: "Alex Admin", expiresAt: "2026-11-29T10:00:00+00:00" } }));
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    openMenu();
    // The API refuses a change of the choices of the user in a support session.
    expect(screen.queryAllByRole("menuitemradio")).toEqual([]);
    expect(screen.getByText("A support session uses the theme of the user. It cannot change it.")).toBeTruthy();
    expect(document.activeElement).toBe(screen.getByRole("menuitem", { name: "Sign out" }));
    expect(api.changes.filter((c) => c.method === "PATCH")).toEqual([]);
  });

  it("signs the user out", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    openMenu();
    fireEvent.click(screen.getByRole("menuitem", { name: "Sign out" }));
    await waitFor(() => expect(screen.getByRole("button", { name: "Sign in" })).toBeTruthy());
  });
});
