const REQUESTED = "refresh_requested";
const UNKNOWN = "refresh_outcome_unknown";
const CORE_REJECTIONS = ["rest_cookie_invalid_nonce", "rest_forbidden", "rest_no_route"];
const REQUEST_TIMEOUT = 90000;

export const WARMUP_STATE_CHANGED = "ekesto-cache-warmup:enabled-changed";

export function canRequestFullRefresh(config, url = config?.url) {
    try {
        return typeof fetch === "function" && typeof AbortController === "function"
            && Boolean(config?.nonce && config.notices && new URL(url).origin === window.location.origin);
    } catch {
        return false;
    }
}

async function postWarmupAction(config, url, payload) {
    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), REQUEST_TIMEOUT);
    try {
        const response = await fetch(url, {
            method: "POST",
            mode: "same-origin",
            credentials: "same-origin",
            redirect: "error",
            cache: "no-store",
            signal: controller.signal,
            headers: {
                "Content-Type": "application/json",
                "X-WP-Nonce": config.nonce,
            },
            body: JSON.stringify(payload),
        });
        const body = await response.json();
        const nonce = response.headers.get("X-WP-Nonce");
        if (nonce) {
            config.nonce = nonce;
        }
        return { status: response.status, ok: response.ok, body };
    } catch {
        // A lost response can follow an applied change. Never replay the POST.
        return null;
    } finally {
        window.clearTimeout(timeout);
    }
}

export async function requestFullRefresh(config, source) {
    if (!canRequestFullRefresh(config)) {
        return "refresh_guard_unavailable";
    }

    const result = await postWarmupAction(config, config.url, { source });
    if (!result) {
        return UNKNOWN;
    }

    const { body, status, ok } = result;
    if (status === 200 && body?.success === true && body.code === REQUESTED) {
        return REQUESTED;
    }

    const code = body?.code;
    const known = typeof code === "string" && Object.prototype.hasOwnProperty.call(config.notices, code);
    if (known && !ok) {
        if (body.success === false && config.notices[code].status === status) {
            return code;
        }
        if (CORE_REJECTIONS.includes(code) && body.data?.status === status
            && (config.notices[code].status === status || (code === "rest_forbidden" && status === 401))) {
            return code;
        }
    }
    return UNKNOWN;
}

export async function requestWarmupState(config, enabled) {
    if (!canRequestFullRefresh(config, config?.toggleUrl) || !config.toggleUrl) {
        return false;
    }

    const result = await postWarmupAction(config, config.toggleUrl, { enabled });
    return result?.status === 200 && result.body?.success === true && result.body.enabled === enabled;
}

export function syncWarmupToolbar(enabled, labels) {
    const root = document.getElementById("wp-admin-bar-ekesto-cache-warmup");
    if (!root || typeof enabled !== "boolean" || !labels) {
        return;
    }

    const state = root.querySelector("#wp-admin-bar-ekesto-cache-warmup-state > .ab-item");
    const toggle = root.querySelector("#wp-admin-bar-ekesto-cache-warmup-toggle > .ab-item");
    const refresh = root.querySelector("#wp-admin-bar-ekesto-cache-warmup-run-full");
    const icon = root.querySelector(".ecw-adminbar-icon-wrap");

    root.dataset.warmupRevision = String(Number(root.dataset.warmupRevision || 0) + 1);
    if (state) {
        state.textContent = enabled ? labels.active : labels.paused;
    }
    if (toggle) {
        toggle.textContent = enabled ? labels.pause : labels.enable;
        try {
            const url = new URL(toggle.href);
            url.searchParams.set("enabled", enabled ? "0" : "1");
            toggle.href = url.href;
        } catch {
            // Leave the existing toggle URL intact if it is unavailable.
        }
    }
    refresh?.classList.toggle("ecw-adminbar-hidden", !enabled);

    const pauseBadge = icon?.querySelector(".ecw-adminbar-pause-indicator");
    if (enabled) {
        pauseBadge?.remove();
    } else if (icon && !pauseBadge) {
        const badge = document.createElement("span");
        badge.className = "ecw-adminbar-pause-indicator";
        badge.setAttribute("aria-hidden", "true");
        icon.appendChild(badge);
    }
}
