import { initializeAdminBarRefresh } from "./admin-bar-refresh";
import { syncWarmupToolbar, WARMUP_STATE_CHANGED } from "./manual-refresh";

const notice = () => document.querySelector(".ecw-adminbar-refresh-notice");
const trigger = () => document.querySelector("#wp-admin-bar-ekesto-cache-warmup-run-full > a");
const root = () => document.getElementById("wp-admin-bar-ekesto-cache-warmup");
const toggle = () => root().querySelector("#wp-admin-bar-ekesto-cache-warmup-toggle > a");

const reply = (status, body) => ({
    status,
    ok: status === 200,
    json: async () => body,
    headers: { get: () => null },
});

function config() {
    return {
        url: `${window.location.origin}/wp-json/ekesto-cache-warmup/v1/run-full`,
        toggleUrl: `${window.location.origin}/wp-json/ekesto-cache-warmup/v1/enabled`,
        nonce: "fresh",
        pausing: "Pausing…",
        enabling: "Enabling…",
        toggleUnknown: "Could not confirm the warmup setting.",
        requesting: "Requesting full cache refresh…",
        failed: "Refresh request failed",
        unknown: "Refresh outcome unknown",
        docs: "https://wpcacheautopilot.com/docs/troubleshooting/",
        links: { log: "/warmup#logging", warmupSettings: "/warmup" },
        warmup: { active: "Active", paused: "Paused", pause: "Pause", enable: "Enable" },
        notices: {
            refresh_requested: { status: 200, message: "Full cache refresh requested" },
            refresh_maintenance: { status: 503, message: "Maintenance in progress.", action: "retry", docs: "refresh-unavailable" },
            warmup_paused: { status: 409, message: "Cache Warmup is paused.", action: "warmupSettings" },
            refresh_outcome_unknown: { status: 500, message: "Check the log before retrying.", uncertain: true, action: "log", docs: "refresh-outcome-unknown" },
            rest_cookie_invalid_nonce: { status: 403, message: "Session expired.", docs: "refresh-session-error" },
        },
    };
}

beforeEach(() => {
    jest.useFakeTimers();
    global.fetch = jest.fn();
    document.body.innerHTML = `
        <div id="wp-admin-bar-ekesto-cache-warmup">
            <a class="ab-item" href="/warmup"><span class="ecw-adminbar-icon-wrap"></span></a>
            <div class="ab-sub-wrapper">
                <div id="wp-admin-bar-ekesto-cache-warmup-toggle">
                    <a class="ab-item" href="/admin-post?enabled=0">Pause</a><p data-toggle-notice hidden></p>
                </div>
                <div id="wp-admin-bar-ekesto-cache-warmup-run-full">
                <a class="ab-item" href="/admin-post">Trigger full cache refresh</a>
                <div class="ecw-adminbar-refresh-notice" tabindex="-1" hidden>
                    <span data-refresh-heading></span><p data-refresh-description></p>
                    <div class="ecw-adminbar-refresh-actions">
                        <button data-refresh-retry>Retry</button><a data-refresh-log>Show log</a>
                        <a data-refresh-settings>Open settings</a><a data-refresh-docs>Troubleshoot</a>
                        <button data-refresh-dismiss>Dismiss</button>
                    </div>
                </div>
            </div>
            </div>
            <span class="ecw-adminbar-refresh-badge" hidden></span>
            <span data-refresh-announcement aria-live="polite"></span>
        </div>`;
});

afterEach(() => {
    document.body.dispatchEvent(new Event("pointermove", { bubbles: true }));
    delete global.fetch;
    jest.useRealTimers();
});

test("keeps feedback outside the action link and restores the latest paused state", async () => {
    let resolve;
    global.fetch.mockReturnValue(new Promise((complete) => { resolve = complete; }));
    const options = config();
    initializeAdminBarRefresh(options);
    trigger().focus();
    trigger().click();
    trigger().click();

    expect(global.fetch).toHaveBeenCalledTimes(1);
    expect(root().dataset.refreshState).toBe("requesting");
    expect(notice().closest("a")).toBeNull();
    expect(document.activeElement).toBe(notice());
    expect(root().querySelector("[data-refresh-announcement]").textContent).toBe(options.requesting);

    syncWarmupToolbar(false, options.warmup);
    resolve(reply(200, { success: true, code: "refresh_requested" }));
    await jest.advanceTimersByTimeAsync(0);
    expect(root().dataset.refreshState).toBe("requested");
    trigger().click();
    expect(global.fetch).toHaveBeenCalledTimes(1);

    await jest.advanceTimersByTimeAsync(5000);
    expect(root().dataset.refreshState).toBeUndefined();
    expect(root().querySelector(".ecw-adminbar-pause-indicator")).not.toBeNull();
    expect(root().querySelector(".ecw-adminbar-refresh-badge").hidden).toBe(true);
    expect(document.activeElement).toBe(toggle());
});

test("offers deliberate retry for confirmed maintenance and keeps the notice until then", async () => {
    global.fetch.mockResolvedValue(reply(503, { success: false, code: "refresh_maintenance", message: "untrusted content" }));
    initializeAdminBarRefresh(config());
    trigger().click();
    await jest.advanceTimersByTimeAsync(6000);

    expect(notice().textContent).toContain("Maintenance in progress.");
    expect(notice().textContent).not.toContain("untrusted content");
    expect(notice().querySelector("[data-refresh-retry]").hidden).toBe(false);
    expect(global.fetch).toHaveBeenCalledTimes(1);
    notice().querySelector("[data-refresh-retry]").click();
    expect(global.fetch).toHaveBeenCalledTimes(2);
    await jest.advanceTimersByTimeAsync(0);
});

test.each([
    ["lost response", () => Promise.reject(new Error("connection lost"))],
    ["unrecognized acknowledgement", async () => reply(200, { success: true })],
    ["malformed error", async () => reply(503, { code: "refresh_maintenance" })],
])("treats a %s as uncertain and dismissal sends nothing", async (label, respond) => {
    global.fetch.mockImplementation(respond);
    initializeAdminBarRefresh(config());
    trigger().click();
    await jest.advanceTimersByTimeAsync(6000);

    expect(notice().textContent).toContain("Refresh outcome unknown");
    expect(notice().querySelector("[data-refresh-retry]").hidden).toBe(true);
    expect(notice().querySelector("[data-refresh-log]").hidden).toBe(false);
    notice().querySelector("[data-refresh-dismiss]").click();
    expect(root().dataset.refreshState).toBeUndefined();
    expect(root().dataset.refreshDismissed).toBe("true");
    expect(document.activeElement).toBe(trigger());
    document.body.dispatchEvent(new Event("pointermove", { bubbles: true }));
    expect(root().dataset.refreshDismissed).toBeUndefined();
    expect(global.fetch).toHaveBeenCalledTimes(1);
});

test("pauses and enables in place using confirmed states and protects against a second click", async () => {
    global.fetch.mockResolvedValueOnce(reply(200, { success: true, enabled: false }))
        .mockResolvedValueOnce(reply(200, { success: true, enabled: true }));
    const listener = jest.fn();
    document.addEventListener(WARMUP_STATE_CHANGED, listener);
    initializeAdminBarRefresh(config());

    toggle().click();
    toggle().click();
    expect(toggle().textContent).toBe("Pausing…");
    expect(global.fetch).toHaveBeenCalledTimes(1);
    expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toEqual({ enabled: false });
    await jest.advanceTimersByTimeAsync(0);
    expect(toggle().textContent).toBe("Enable");
    expect(root().querySelector(".ecw-adminbar-pause-indicator")).not.toBeNull();
    expect(trigger().parentElement.classList.contains("ecw-adminbar-hidden")).toBe(true);
    expect(listener.mock.calls[0][0].detail).toBe(false);

    toggle().click();
    expect(JSON.parse(global.fetch.mock.calls[1][1].body)).toEqual({ enabled: true });
    await jest.advanceTimersByTimeAsync(0);
    expect(toggle().textContent).toBe("Pause");
    expect(trigger().parentElement.classList.contains("ecw-adminbar-hidden")).toBe(false);
    expect(listener.mock.calls[1][0].detail).toBe(true);
    document.removeEventListener(WARMUP_STATE_CHANGED, listener);
});

test("keeps the last confirmed Warmup state when the toggle response is lost", async () => {
    global.fetch.mockRejectedValue(new Error("connection lost"));
    initializeAdminBarRefresh(config());
    toggle().click();
    await jest.advanceTimersByTimeAsync(0);
    expect(toggle().textContent).toBe("Pause");
    expect(root().querySelector("[data-toggle-notice]").textContent).toBe("Could not confirm the warmup setting.");
    expect(global.fetch).toHaveBeenCalledTimes(1);
});

test("clears the toggle's pointer focus styling when keyboard navigation resumes", async () => {
    global.fetch.mockResolvedValue(reply(200, { success: true, enabled: false }));
    initializeAdminBarRefresh(config());
    toggle().focus();
    toggle().dispatchEvent(new MouseEvent("click", { detail: 1, bubbles: true, cancelable: true }));
    await jest.advanceTimersByTimeAsync(0);

    expect(toggle().hasAttribute("data-pointer-activated")).toBe(true);
    expect(document.activeElement).toBe(toggle());
    toggle().dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", bubbles: true }));
    expect(toggle().hasAttribute("data-pointer-activated")).toBe(false);
});

test("never replays a POST on an expired REST nonce", async () => {
    global.fetch.mockResolvedValue(reply(403, { code: "rest_cookie_invalid_nonce", data: { status: 403 } }));
    initializeAdminBarRefresh(config());
    trigger().click();
    await jest.advanceTimersByTimeAsync(0);

    expect(notice().textContent).toContain("Session expired.");
    expect(notice().querySelector("[data-refresh-retry]").hidden).toBe(true);
    expect(global.fetch).toHaveBeenCalledTimes(1);
});
