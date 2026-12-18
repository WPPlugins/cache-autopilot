import { canRequestFullRefresh, requestFullRefresh, requestWarmupState, syncWarmupToolbar, WARMUP_STATE_CHANGED } from "./manual-refresh";

const ACKNOWLEDGEMENT_TIME = 5000;

export function initializeAdminBarRefresh(config) {
    const root = document.getElementById("wp-admin-bar-ekesto-cache-warmup");
    const row = root?.querySelector("#wp-admin-bar-ekesto-cache-warmup-run-full");
    const trigger = row?.querySelector(":scope > a.ab-item");
    const notice = row?.querySelector(".ecw-adminbar-refresh-notice");
    const badge = root?.querySelector(".ecw-adminbar-refresh-badge");
    const announcement = root?.querySelector("[data-refresh-announcement]");
    if (!trigger || !notice || !badge || !announcement || !config?.notices?.refresh_outcome_unknown
        || !canRequestFullRefresh(config)) {
        return;
    }

    const heading = notice.querySelector("[data-refresh-heading]");
    const description = notice.querySelector("[data-refresh-description]");
    const actions = notice.querySelector(".ecw-adminbar-refresh-actions");
    const retry = notice.querySelector("[data-refresh-retry]");
    const log = notice.querySelector("[data-refresh-log]");
    const settings = notice.querySelector("[data-refresh-settings]");
    const docs = notice.querySelector("[data-refresh-docs]");
    const dismiss = notice.querySelector("[data-refresh-dismiss]");
    const menu = root.querySelector(":scope > .ab-sub-wrapper");
    const toggle = root.querySelector("#wp-admin-bar-ekesto-cache-warmup-toggle > .ab-item");
    const toggleNotice = root.querySelector("[data-toggle-notice]");

    function keepMenuInViewport() {
        const width = menu.getBoundingClientRect().width;
        if (!width) {
            return;
        }

        const viewport = document.documentElement.clientWidth;
        const anchor = root.getBoundingClientRect();
        const rtl = getComputedStyle(root).direction === "rtl";
        const start = rtl ? viewport - anchor.right : anchor.left;
        const fittedStart = Math.max(0, Math.min(start, viewport - width));
        menu.style.setProperty("--ecw-refresh-menu-offset", `${fittedStart - start}px`);
    }

    if (menu && typeof ResizeObserver === "function") {
        root.classList.add("ecw-adminbar-refresh-enhanced");
        const menuSize = new ResizeObserver(keepMenuInViewport);
        menuSize.observe(menu);
        window.addEventListener("resize", keepMenuInViewport);
    }

    function setLink(link, href) {
        if (href) {
            link.href = href;
        } else {
            link.removeAttribute("href");
        }
        link.hidden = !href;
    }

    function show(state, title, detail = "") {
        const moveFocus = document.activeElement === trigger || actions.contains(document.activeElement);
        root.dataset.refreshState = state;
        row.dataset.refreshState = state;
        heading.textContent = title;
        description.textContent = detail;
        description.hidden = detail === "";
        actions.hidden = state !== "error";
        notice.hidden = false;
        badge.hidden = false;
        trigger.hidden = true;
        if (moveFocus) {
            notice.focus({ preventScroll: true });
        }
        announcement.textContent = detail ? `${title}. ${detail}` : title;
    }

    function restore(forceFocus = false) {
        const moveFocus = forceFocus || notice.contains(document.activeElement);
        delete root.dataset.refreshState;
        delete row.dataset.refreshState;
        notice.hidden = true;
        badge.hidden = true;
        trigger.hidden = false;
        announcement.textContent = "";
        if (moveFocus) {
            const target = row.classList.contains("ecw-adminbar-hidden")
                ? toggle ?? root.querySelector(":scope > .ab-item") : trigger;
            target?.focus({ preventScroll: true });
        }
    }

    function releaseDismissedMenu() {
        delete root.dataset.refreshDismissed;
        document.removeEventListener("pointermove", releaseOnPointerExit);
        document.removeEventListener("pointerdown", releaseOnPointerExit);
        menu?.removeEventListener("focusout", releaseOnFocusExit);
    }

    function releaseOnPointerExit(event) {
        if (!root.contains(event.target)) {
            releaseDismissedMenu();
        }
    }

    function releaseOnFocusExit(event) {
        if (!menu.contains(event.relatedTarget)) {
            releaseDismissedMenu();
        }
    }

    function dismissNotice() {
        // The shorter row can leave the pointer outside the menu as it collapses.
        // Keep it open until the user moves away or leaves it with the keyboard.
        root.dataset.refreshDismissed = "true";
        restore(true);
        document.addEventListener("pointermove", releaseOnPointerExit);
        document.addEventListener("pointerdown", releaseOnPointerExit);
        menu?.addEventListener("focusout", releaseOnFocusExit);
    }

    function showToggleNotice(message) {
        toggleNotice.textContent = message;
        toggleNotice.hidden = !message;
        announcement.textContent = message;
    }

    function toggleTarget() {
        return new URL(toggle.href).searchParams.get("enabled") === "1";
    }

    async function changeWarmup() {
        if (root.dataset.settingsSaving) {
            showToggleNotice(config.settingsSaving);
            return;
        }

        const enabled = toggleTarget();
        root.dataset.warmupChanging = "true";
        toggle.setAttribute("aria-disabled", "true");
        showToggleNotice("");
        toggle.textContent = enabled ? config.enabling : config.pausing;
        announcement.textContent = toggle.textContent;

        try {
            if (await requestWarmupState(config, enabled)) {
                syncWarmupToolbar(enabled, config.warmup);
                document.dispatchEvent(new CustomEvent(WARMUP_STATE_CHANGED, { detail: enabled }));
                announcement.textContent = enabled ? config.warmup.active : config.warmup.paused;
            } else {
                showToggleNotice(config.toggleUnknown);
            }
        } finally {
            delete root.dataset.warmupChanging;
            toggle.removeAttribute("aria-disabled");
            toggle.textContent = toggleTarget() ? config.warmup.enable : config.warmup.pause;
        }
    }

    function opensConfirmation(event) {
        return event.ctrlKey || event.metaKey || event.shiftKey || event.altKey;
    }

    async function submit() {
        const previousRevision = root.dataset.warmupRevision;
        show("requesting", config.requesting);
        const code = await requestFullRefresh(config, "admin_bar");
        const result = config.notices[code] ?? config.notices.refresh_outcome_unknown;

        if (code === "refresh_requested") {
            show("requested", result.message);
            window.setTimeout(restore, ACKNOWLEDGEMENT_TIME);
            return;
        }

        if (code === "warmup_paused" && root.dataset.warmupRevision === previousRevision) {
            syncWarmupToolbar(false, config.warmup);
        }
        retry.hidden = result.action !== "retry";
        setLink(log, result.action === "log" ? config.links.log : "");
        const settingsPage = result.action === "warmupSettings" || result.action === "invalidatorSettings";
        setLink(settings, settingsPage ? config.links[result.action] : "");
        setLink(docs, result.docs ? `${config.docs}#${result.docs}` : "");
        show("error", result.uncertain ? config.unknown : config.failed, result.message);
    }

    trigger.addEventListener("click", (event) => {
        if (opensConfirmation(event)) {
            return; // Opening the non-mutating confirmation remains available.
        }
        event.preventDefault();
        if (!row.dataset.refreshState && !row.classList.contains("ecw-adminbar-hidden")) {
            void submit();
        }
    });
    retry.addEventListener("click", () => {
        if (row.dataset.refreshState === "error" && !retry.hidden) {
            void submit();
        }
    });
    dismiss.addEventListener("click", dismissNotice);

    if (toggle && toggleNotice && config.toggleUrl && canRequestFullRefresh(config, config.toggleUrl)) {
        const clearPointerActivation = () => delete toggle.dataset.pointerActivated;
        toggle.addEventListener("blur", clearPointerActivation);
        toggle.addEventListener("keydown", clearPointerActivation);
        toggle.addEventListener("click", (event) => {
            if (opensConfirmation(event)) {
                return;
            }
            event.preventDefault();
            // Clicking an already keyboard-focused link can leave :focus-visible matched.
            toggle.toggleAttribute("data-pointer-activated", event.detail > 0);
            if (!root.dataset.warmupChanging) {
                void changeWarmup();
            }
        });
    }
}

if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", () => initializeAdminBarRefresh(window.EkestoCacheWarmupRefresh), { once: true });
} else {
    initializeAdminBarRefresh(window.EkestoCacheWarmupRefresh);
}
