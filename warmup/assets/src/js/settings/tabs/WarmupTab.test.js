import { act } from "react";
import { createRoot } from "@wordpress/element";
import WarmupTab from "./WarmupTab";

jest.mock("@wordpress/components", () => ({
    Button: ({ children }) => <button type="button">{children}</button>,
    ToggleControl: () => null,
    TextareaControl: ({ label, help, onChange, "aria-invalid": invalid, ...props }) => (
        <label>
            {label}
            <textarea {...props} aria-invalid={invalid} onChange={(event) => onChange(event.target.value)} />
            {help}
        </label>
    ),
}));

jest.mock("@wordpress/icons", () => ({ Icon: () => null }));

it("groups URL settings and keeps sitemap preview and line errors working", async () => {
    global.IS_REACT_ACT_ENVIRONMENT = true;
    const container = document.createElement("div");
    document.body.appendChild(container);
    const root = createRoot(container);
    const setOptions = jest.fn();
    const onEditAdditionalUrls = jest.fn();
    const sitemap = "https://site.test/sitemap.xml";
    const options = { general: { enabled: true, sitemaps: sitemap, manual_urls: "/excluded/" } };
    const render = (saved, additionalUrlErrors = []) => root.render(
        <WarmupTab
            options={saved}
            setOptions={setOptions}
            savedSitemapUrls={[sitemap]}
            additionalUrlErrors={additionalUrlErrors}
            onEditAdditionalUrls={onEditAdditionalUrls}
        />,
    );
    const edit = (textarea, value) => {
        Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, "value").set.call(textarea, value);
        textarea.dispatchEvent(new Event("input", { bubbles: true }));
    };

    try {
        await act(async () => render(options));
        const sections = [...container.querySelectorAll("h2")];
        expect(sections.map((heading) => heading.textContent)).toEqual(["General", "Sitemaps", "Warmup URLs"]);
        expect(sections[1].closest(".ekesto-settings-panel").querySelectorAll("textarea")).toHaveLength(1);
        const warmupPanel = sections[2].closest(".ekesto-settings-panel");
        expect(warmupPanel.querySelector(".ekesto-settings-panel__header-help").hash).toBe("#warmup-urls");
        expect([...warmupPanel.querySelectorAll("a")].find((link) => link.textContent.includes("Add URLs dynamically")).hash)
            .toBe("#filter-ekesto_cw_full_warmup_additional_urls");
        const [field, exclusions] = warmupPanel.querySelectorAll("textarea");
        expect(exclusions.value).toBe("/excluded/");
        expect(field.value).toBe("");

        const value = "https://site.test/absolute/\n/relative/";
        await act(async () => edit(field, value));
        const saved = { general: { ...options.general, additional_urls: value } };
        expect(setOptions).toHaveBeenLastCalledWith(saved);

        await act(async () => render(saved, ["Line 2 must be a frontend URL on this site."]));
        expect(field.value).toBe(value);
        expect(field.getAttribute("aria-invalid")).toBe("true");
        expect(container.querySelector('[role="alert"]').textContent).toContain("Line 2");
        expect(container.querySelector(".ecw-sitemap-preview a").href).toBe(sitemap);

        await act(async () => edit(field, ""));
        expect(setOptions).toHaveBeenLastCalledWith({ general: { ...options.general, additional_urls: "" } });
        expect(onEditAdditionalUrls).toHaveBeenCalledTimes(2);
    } finally {
        await act(async () => root.unmount());
        container.remove();
    }
});
