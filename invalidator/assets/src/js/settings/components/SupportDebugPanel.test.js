import { act } from "react";
import { createRoot } from "@wordpress/element";
import apiFetch from "@wordpress/api-fetch";
import SupportDebugPanel from "./SupportDebugPanel";

jest.mock("@wordpress/api-fetch", () => jest.fn());
jest.mock("@wordpress/components", () => ({
    Button: ({ children, disabled, label, onClick, type = "button" }) => (
        <button type={type} disabled={disabled} aria-label={label} onClick={onClick}>
            {children}
        </button>
    ),
    Icon: () => null,
    Notice: ({ children }) => <p>{children}</p>,
    RadioControl: ({ options, selected, onChange }) => options.map(({ label, value }) => (
        <label key={value}>
            <input
                type="radio"
                name="test-radio"
                value={value}
                checked={selected === value}
                onChange={() => onChange(value)}
            />
            {label}
        </label>
    )),
    TextControl: ({ name, value, onChange }) => (
        <input name={name} value={value} onChange={(event) => onChange(event.target.value)} />
    ),
    ToggleControl: ({ checked, disabled, label, onChange }) => (
        <label>
            <input
                type="checkbox"
                checked={checked}
                disabled={disabled}
                onChange={(event) => onChange(event.target.checked)}
            />
            {label}
        </label>
    ),
}));
jest.mock("@wordpress/icons", () => ({ seen: {}, trash: {} }));
jest.mock("../config", () => ({
    REST_NAMESPACE: "ekesto-cache-invalidator/v1",
    SETTINGS_BOOT: {
        supportExports: {
            warmupLog: { url: "/wp-admin/admin-post.php", action: "export-log", nonce: "nonce" },
        },
    },
}));

const noLog = (enabled) => ({ enabled, has_log: false });
const available = { enabled: true, has_log: true, file_size_human: "1 KB", filename: "support.log" };

describe("Support debug status", () => {
    let root;
    let container;
    let visibility;

    const downloadButton = () => Array.from(container.querySelectorAll("button")).find(
        (button) => button.textContent === "Download Log",
    );

    beforeEach(() => {
        global.IS_REACT_ACT_ENVIRONMENT = true;
        jest.useFakeTimers();
        apiFetch.mockReset();
        visibility = jest.spyOn(document, "visibilityState", "get").mockReturnValue("visible");
        container = document.createElement("div");
        document.body.appendChild(container);
        root = createRoot(container);
    });

    afterEach(async () => {
        await act(async () => root.unmount());
        container.remove();
        visibility.mockRestore();
        jest.useRealTimers();
    });

    it("enables Download when the first log arrives and stops checking when hidden or closed", async () => {
        apiFetch.mockResolvedValueOnce(noLog(true)).mockResolvedValue(available);
        await act(async () => root.render(<SupportDebugPanel />));
        expect(downloadButton().disabled).toBe(true);
        expect(container.textContent).toContain("Waiting for the first log entry.");
        const numberInput = container.querySelector("[name=log_limit]");

        await act(async () => jest.advanceTimersByTimeAsync(3000));
        expect(downloadButton().disabled).toBe(false);
        expect(container.querySelector("[name=log_limit]")).toBe(numberInput);
        expect(apiFetch).toHaveBeenCalledTimes(2);

        visibility.mockReturnValue("hidden");
        await act(async () => document.dispatchEvent(new Event("visibilitychange")));
        await act(async () => jest.advanceTimersByTimeAsync(9000));
        expect(apiFetch).toHaveBeenCalledTimes(2);

        visibility.mockReturnValue("visible");
        await act(async () => document.dispatchEvent(new Event("visibilitychange")));
        expect(apiFetch).toHaveBeenCalledTimes(3);
        await act(async () => root.render(null));
        await act(async () => jest.advanceTimersByTimeAsync(9000));
        expect(apiFetch).toHaveBeenCalledTimes(3);
    });

    it("cancels the active status request on delete and ignores a late reply", async () => {
        let finishRead;
        apiFetch
            .mockResolvedValueOnce(available)
            .mockReturnValueOnce(new Promise((resolve) => { finishRead = resolve; }))
            .mockResolvedValue(noLog(true));

        await act(async () => root.render(<SupportDebugPanel />));
        await act(async () => jest.advanceTimersByTimeAsync(9000));
        expect(apiFetch).toHaveBeenCalledTimes(2);
        const [, activeRead] = apiFetch.mock.calls;
        const deleteButton = container.querySelector('[aria-label="Delete log"]');
        await act(async () => deleteButton.click());
        expect(activeRead[0].signal.aborted).toBe(true);
        expect(apiFetch.mock.calls[2][0].method).toBe("DELETE");
        expect(downloadButton().disabled).toBe(true);

        await act(async () => finishRead(available));
        expect(downloadButton().disabled).toBe(true);
    });

    it("only submits a row count for the last rows option", async () => {
        apiFetch.mockResolvedValue(noLog(false));
        await act(async () => root.render(<SupportDebugPanel />));
        const form = container.querySelector("form");
        expect(new FormData(form).get("log_limit")).toBe("100");

        await act(async () => form.querySelector('input[type="radio"][value="all"]').click());
        expect(new FormData(form).get("log_scope")).toBe("all");
        expect(new FormData(form).has("log_limit")).toBe(false);
    });
});
