import { useCallback, useEffect, useRef, useState } from "@wordpress/element";
import { Button, Icon, Notice, ToggleControl } from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import { seen, trash } from "@wordpress/icons";
import apiFetch from "@wordpress/api-fetch";

import {
    REST_NAMESPACE,
    REST_ROOT,
    SETTINGS_BOOT,
} from "../config";
import SupportExportRows from "./SupportExportRows";
import saveBlob from "../utils/save-blob";

const ROUTE_BASE = `/${REST_NAMESPACE}/support-debug`;
const STATUS_INTERVAL_MS = 3000;
const MAX_RETRY_INTERVAL_MS = 30000;

const normalizeStatus = (status) => ({
    enabled: status?.enabled === true,
    hasLog: status?.has_log === true,
    sizeLabel: typeof status?.file_size_human === "string" ? status.file_size_human : "",
    filename: typeof status?.filename === "string" ? status.filename : "",
});

/**
 * Self-contained support debug panel.
 *
 * Manages its own state and REST calls — does not participate
 * in the main settings save/reset/isDirty lifecycle.
 */
export default function SupportDebugPanel() {
    return (
        <div className='ekesto-support-debug'>
            <SupportDebugLog />
            <SupportExportRows />
        </div>
    );
}

function SupportDebugLog() {
    const [status, setStatus] = useState(() => normalizeStatus(SETTINGS_BOOT.supportDebug));
    const [statusReady, setStatusReady] = useState(false);
    const [statusStale, setStatusStale] = useState(false);
    const [isBusy, setIsBusy] = useState(false);
    const [isMutating, setIsMutating] = useState(false);
    const [error, setError] = useState("");
    const stopPolling = useRef(null);
    const { enabled, hasLog, sizeLabel, filename } = status;

    const syncStatus = useCallback((response) => {
        if (typeof response?.enabled !== "boolean" || typeof response?.has_log !== "boolean") {
            throw new Error(__("Unable to read the support log status.", "cache-autopilot"));
        }
        const next = normalizeStatus(response);
        setStatus((current) => (
            current.enabled === next.enabled
            && current.hasLog === next.hasLog
            && current.sizeLabel === next.sizeLabel
            && current.filename === next.filename
                ? current
                : next
        ));
        setStatusReady(true);
        setStatusStale(false);
    }, []);

    useEffect(() => {
        if (isMutating) {
            return undefined;
        }

        let timer;
        let request;
        let failures = 0;
        const stop = () => {
            window.clearTimeout(timer);
            request?.abort();
            request = null;
        };
        const refresh = async () => {
            if (document.visibilityState !== "visible") {
                return;
            }
            const controller = new AbortController();
            request = controller;
            let delay = STATUS_INTERVAL_MS;
            try {
                const response = await apiFetch({
                    path: ROUTE_BASE,
                    signal: controller.signal,
                });
                if (!controller.signal.aborted) {
                    syncStatus(response);
                    failures = 0;
                }
            } catch (err) {
                if (controller.signal.aborted) {
                    return;
                }
                failures++;
                const code = err?.data?.status;
                if (code === 401 || code === 403) {
                    setStatusReady(false);
                    setStatusStale(true);
                    delay = 0;
                } else if (failures >= 2) {
                    setStatusStale(true);
                    delay = Math.min(STATUS_INTERVAL_MS * 2 ** (failures - 1), MAX_RETRY_INTERVAL_MS);
                }
            } finally {
                if (request === controller) {
                    request = null;
                    if (delay > 0 && document.visibilityState === "visible") {
                        timer = window.setTimeout(refresh, delay);
                    }
                }
            }
        };
        const syncVisibility = () => {
            stop();
            if (document.visibilityState === "visible") {
                failures = 0;
                refresh();
            }
        };

        stopPolling.current = stop;
        document.addEventListener("visibilitychange", syncVisibility);
        syncVisibility();
        return () => {
            stop();
            stopPolling.current = null;
            document.removeEventListener("visibilitychange", syncVisibility);
        };
    }, [isMutating, syncStatus]);

    const mutateStatus = useCallback(
        async (request, fallbackError) => {
            // Cancel the active read before the mutation, even before React runs effect cleanup.
            stopPolling.current?.();
            setIsMutating(true);
            setIsBusy(true);
            setError("");
            try {
                syncStatus(await apiFetch(request));
            } catch (err) {
                setError(err.message || fallbackError);
            } finally {
                setIsMutating(false);
                setIsBusy(false);
            }
        },
        [syncStatus],
    );

    const handleToggle = (next) => mutateStatus({
        path: ROUTE_BASE,
        method: "POST",
        data: { enabled: next },
    }, __("Failed to toggle support debug.", "cache-autopilot"));

    const handleDelete = () => mutateStatus({
        path: `${ROUTE_BASE}/log`,
        method: "DELETE",
    }, __("Failed to delete log file.", "cache-autopilot"));

    const handleDownload = useCallback(async () => {
        setIsBusy(true);
        setError("");
        try {
            const response = await apiFetch({
                path: `${ROUTE_BASE}/download`,
                parse: false,
            });
            saveBlob(await response.blob(), filename || "cache-autopilot-support.txt");
        } catch (err) {
            setError(
                err.message || __("Failed to download log file.", "cache-autopilot"),
            );
        } finally {
            setIsBusy(false);
        }
    }, [filename]);

    const handleView = useCallback(async () => {
        setIsBusy(true);
        setError("");

        // Pre-open tab synchronously from user gesture (popup-safe).
        const newTab = window.open("", "_blank");
        if (!newTab) {
            setError(
                __("Popup blocked. Please allow popups and try again.", "cache-autopilot"),
            );
            setIsBusy(false);
            return;
        }

        // Security hardening.
        newTab.opener = null;

        // Immediate placeholder to keep popup heuristics satisfied.
        newTab.document.write("Loading debug log...");
        newTab.document.close();

        try {
            const res = await apiFetch({
                path: `${ROUTE_BASE}/view-token`,
                method: "POST",
            });

            const token =
                res && typeof res.token === "string" ? res.token : "";
            if (token === "") {
                throw new Error("Token missing");
            }

            const restRoot = REST_ROOT || `${window.location.origin}/wp-json/`;
            const viewUrl = `${restRoot.replace(/\/+$/, "")}${ROUTE_BASE}/view?token=${encodeURIComponent(token)}&t=${Date.now()}`;
            newTab.location.href = viewUrl;
        } catch {
            // Graceful fallback in the already opened tab.
            if (newTab && newTab.document && newTab.document.body) {
                newTab.document.body.innerText = "Failed to load debug log.";
            }
            setError(
                __(
                    "Failed to open debug log.",
                    "cache-autopilot",
                ),
            );
        } finally {
            setIsBusy(false);
        }
    }, []);

    const canUseLog = statusReady && hasLog && !isBusy;

    return (
        <div className='ekesto-support-debug__row'>
            <ToggleControl
                __nextHasNoMarginBottom
                label={__("Support debug mode", "cache-autopilot")}
                help={__(
                    "Write diagnostic events to a downloadable log file.",
                    "cache-autopilot",
                )}
                checked={enabled}
                onChange={handleToggle}
                disabled={isBusy || !statusReady}
            />

            <div className='ekesto-support-debug__log-container'>
                {error && (
                    <Notice
                        status='error'
                        isDismissible
                        onDismiss={() => setError("")}
                    >
                        {error}
                    </Notice>
                )}

                {statusStale && (
                    <p className='ekesto-support-debug__status' role='status'>
                        {__("Could not check the current log status.", "cache-autopilot")}
                    </p>
                )}

                {!statusReady && !statusStale && (
                    <p className='ekesto-support-debug__status'>
                        {__("Checking log status…", "cache-autopilot")}
                    </p>
                )}

                {statusReady && !enabled && (
                    <p className='ekesto-support-debug__status'>
                        {__(
                            "Enable support debug mode to start collecting diagnostic logs.",
                            "cache-autopilot",
                        )}
                    </p>
                )}

                {statusReady && enabled && (
                    <div className='ekesto-support-debug__actions'>
                        <Button
                            variant='secondary'
                            onClick={handleDownload}
                            disabled={!canUseLog}
                            size='compact'
                        >
                            {__("Download Log", "cache-autopilot")}
                        </Button>
                        <span className='ekesto-support-debug__size'>
                            {hasLog ? sizeLabel : __("Waiting for the first log entry.", "cache-autopilot")}
                        </span>
                        <Button
                            variant='tertiary'
                            onClick={handleView}
                            disabled={!canUseLog}
                            size='compact'
                            icon={<Icon icon={seen} />}
                            label={__("View log", "cache-autopilot")}
                        />
                        <Button
                            variant='tertiary'
                            isDestructive
                            onClick={handleDelete}
                            disabled={!canUseLog}
                            size='compact'
                            icon={<Icon icon={trash} />}
                            label={__("Delete log", "cache-autopilot")}
                        />
                    </div>
                )}
            </div>
        </div>
    );
}
