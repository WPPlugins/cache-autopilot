import { act } from "react";
import { createRoot, useState } from "@wordpress/element";
import apiFetch from "@wordpress/api-fetch";
import RecentLogDetails, { formatEventErrorHint } from "./RecentLogDetails";
import RecentLogs from "./RecentLogs";

jest.mock("@wordpress/api-fetch", () => jest.fn());
jest.mock("@wordpress/components", () => ({
    Button: ({ children, onClick, disabled, "aria-label": ariaLabel }) => (
        <button type="button" onClick={onClick} disabled={disabled} aria-label={ariaLabel}>
            {children}
        </button>
    ),
    Notice: () => null,
    Spinner: () => null,
}));
jest.mock("@wordpress/icons", () => ({
    check: {},
    close: {},
    closeSmall: {},
    copy: {},
    copySmall: {},
    external: {},
}));

describe("formatEventErrorHint", () => {
    it("hides the generic HTTP error for pagination not-found results", () => {
        expect(formatEventErrorHint("http_404", "pagination_not_found")).toBe("");
    });

    it("preserves the error for an ordinary failed 404", () => {
        expect(formatEventErrorHint("http_404", "failed")).toBe("http_404");
    });
});

describe("RecentLogDetails", () => {
    let container;
    let root;

    beforeEach(() => {
        global.IS_REACT_ACT_ENVIRONMENT = true;
        jest.useFakeTimers();
        container = document.createElement("div");
        document.body.appendChild(container);
        root = createRoot(container);
        apiFetch.mockReset();
    });

    afterEach(async () => {
        await act(async () => root.unmount());
        container.remove();
        jest.useRealTimers();
    });

    it("shows a neutral WooCommerce reason below the URL", async () => {
        const results = [
            "skipped_woocommerce_page",
            "skipped_membership_miss",
            "warmed",
            "failed",
            "pagination_not_found",
        ];
        const log = {
            id: 7,
            status: "finished",
            event_rows: results.map((result, index) => ({
                url: `https://example.test/page-${index}/`,
                result,
                error: result === "skipped_membership_miss" ? "stale_sitemap_membership" : "",
            })),
        };

        await act(async () => root.render(<RecentLogDetails log={log} detailsId="details-7" />));

        const labels = Array.from(container.querySelectorAll(".ecw-log-table__result-pill"));
        expect(labels.map((label) => label.textContent)).toEqual([
            "Skipped", "Skipped", "Warmed", "Failed", "Not found",
        ]);
        const urlCell = labels[0].closest("tr").querySelector(".ecw-log-table__url-cell");
        const skipReason = urlCell.querySelector(".description");
        expect(urlCell.firstChild.textContent).toBe("https://example.test/page-0/");
        expect(skipReason.textContent).toBe("Cache disabled");
        expect(skipReason.style.color).toBe("inherit");
        expect(labels[1].closest("tr").querySelector(".description")?.textContent).toContain(
            "no longer present in the current sitemap membership cache",
        );
        expect(container.textContent.match(/Cache disabled/g)).toHaveLength(1);
    });

    it("refreshes loaded results and keeps them through a details remount", async () => {
        const urls = Array.from({ length: 230 }, (_, index) => `https://example.test/${index + 1}/`);
        const makeRow = (url, result, recorded = false) => ({
            url,
            result,
            status_code: recorded ? 200 : 0,
            duration_ms: recorded ? 123 : 0,
        });
        const previewRows = urls.slice(0, 20).map((url, index) => makeRow(
            url,
            index === 0 ? "warmed" : index === 1 ? "processed" : "queued",
        ));
        let recordedCount = 0;
        let responseStatus = "running";
        const makeLog = (rows, total, status = "running") => ({
            id: 7,
            status,
            event_rows: rows,
            event_rows_total: total,
            event_rows_shown: rows.length,
            event_rows_overflow: total - rows.length,
        });
        apiFetch.mockImplementation(({ path }) => {
            const limit = Number(path.split("limit=")[1]);
            const rows = urls.slice(0, limit).map((url, index) => makeRow(
                url,
                index < recordedCount ? "warmed" : "queued",
                index < recordedCount,
            ));
            return Promise.resolve({ log: makeLog(rows, 230, responseStatus) });
        });

        const DetailsHarness = ({ show = true, log }) => {
            const [detailView, setDetailView] = useState({
                logId: log.id,
                visibleLimit: 0,
                loadedLogDetails: null,
            });
            return show ? (
                <RecentLogDetails
                    log={log}
                    detailsId="details-7"
                    detailView={detailView}
                    setDetailView={setDetailView}
                />
            ) : null;
        };
        const initialLog = makeLog(previewRows, 230);

        await act(async () => {
            root.render(<DetailsHarness log={initialLog} />);
        });
        expect(container.querySelectorAll("tbody tr")).toHaveLength(20);
        expect(container.querySelectorAll("tbody tr")[1].textContent).toContain("Processed");

        const loadNext = Array.from(container.querySelectorAll("button"))
            .find((button) => button.textContent === "Load next 200 URLs");
        await act(async () => loadNext.click());
        expect(apiFetch).toHaveBeenCalledWith({
            path: "/ekesto-cache-warmup/v1/logs/7/details?limit=220",
        });
        expect(container.querySelectorAll("tbody tr")).toHaveLength(220);
        expect(container.querySelectorAll("tbody tr")[0].textContent).toContain(urls[0]);

        recordedCount = 2;
        await act(async () => {
            jest.advanceTimersByTime(2000);
        });
        expect(apiFetch).toHaveBeenCalledTimes(2);
        expect(container.querySelectorAll("tbody tr")).toHaveLength(220);
        expect(container.querySelectorAll("tbody tr")[1].textContent).toContain("Warmed");
        expect(container.querySelectorAll("tbody tr")[1].textContent).toContain(urls[1]);
        expect(container.querySelectorAll("tbody tr")[1].textContent).toContain("200");
        expect(container.querySelectorAll("tbody tr")[1].textContent).toContain("123");

        await act(async () => root.render(<DetailsHarness log={initialLog} show={false} />));
        await act(async () => root.render(<DetailsHarness log={initialLog} />));
        expect(container.querySelectorAll("tbody tr")).toHaveLength(220);

        const loadLast = Array.from(container.querySelectorAll("button"))
            .find((button) => button.textContent === "Load next 10 URLs");
        await act(async () => loadLast.click());
        expect(apiFetch).toHaveBeenLastCalledWith({
            path: "/ekesto-cache-warmup/v1/logs/7/details?limit=230",
        });
        expect(container.querySelectorAll("tbody tr")).toHaveLength(230);

        recordedCount = 230;
        responseStatus = "finished";
        await act(async () => {
            jest.advanceTimersByTime(2000);
        });
        expect(container.querySelectorAll("tbody tr")).toHaveLength(230);
        expect(container.querySelectorAll("tbody tr")[229].textContent).toContain("Warmed");
    });

    it("retains the loaded page when the log table briefly has no rows", async () => {
        const urls = Array.from({ length: 230 }, (_, index) => `https://example.test/${index + 1}/`);
        const makeLog = (rows) => ({
            id: 7,
            mode: "full",
            status: "running",
            event_rows: rows,
            event_rows_total: 230,
            event_rows_shown: rows.length,
            event_rows_overflow: 230 - rows.length,
        });
        const preview = makeLog(urls.slice(0, 20).map((url) => ({ url, result: "queued" })));
        apiFetch.mockResolvedValue({
            log: makeLog(urls.slice(0, 220).map((url) => ({ url, result: "queued" }))),
        });

        await act(async () => root.render(<RecentLogs logs={[preview]} />));
        const openDetails = container.querySelector('button[aria-label="View URL details"]');
        await act(async () => openDetails.click());
        const loadNext = Array.from(container.querySelectorAll("button"))
            .find((button) => button.textContent === "Load next 200 URLs");
        await act(async () => loadNext.click());
        expect(container.querySelectorAll(".ecw-log-table__details-table tbody tr")).toHaveLength(220);

        await act(async () => root.render(<RecentLogs logs={[]} />));
        await act(async () => root.render(<RecentLogs logs={[preview]} />));
        expect(container.querySelector('button[aria-label="Hide URL details"]')).not.toBeNull();
        expect(container.querySelectorAll(".ecw-log-table__details-table tbody tr")).toHaveLength(220);
    });
});
