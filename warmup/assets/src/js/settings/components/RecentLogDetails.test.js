import { formatEventErrorHint } from "./RecentLogDetails";

jest.mock("@wordpress/api-fetch", () => jest.fn());
jest.mock("@wordpress/components", () => ({
    Button: () => null,
    Notice: () => null,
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
