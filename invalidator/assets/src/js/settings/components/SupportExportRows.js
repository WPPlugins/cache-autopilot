import { useState } from "@wordpress/element";
import { Button, Notice, RadioControl, TextControl } from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import apiFetch from "@wordpress/api-fetch";
import { SETTINGS_BOOT } from "../config";
import saveBlob from "../utils/save-blob";

const exportsConfig = SETTINGS_BOOT.supportExports || {};

export default function SupportExportRows() {
    return (
        <>
            {(exportsConfig.invalidatorSettingsPath || exportsConfig.warmupSettingsPath) && (
                <SettingsExportRow />
            )}
            {exportsConfig.warmupLog?.url && exportsConfig.warmupLog?.action && exportsConfig.warmupLog?.nonce && (
                <WarmupLogExportRow config={exportsConfig.warmupLog} />
            )}
        </>
    );
}

function SettingsExportRow() {
    const [pending, setPending] = useState("");
    const [error, setError] = useState("");

    const download = async (path, engine) => {
        setPending(engine);
        setError("");
        try {
            const response = await apiFetch({ path });
            if (response?.engine !== engine || !response.settings) {
                throw new Error(__("The settings export is unavailable.", "cache-autopilot"));
            }
            const { download_filename: filename, ...snapshot } = response;
            const fallback = `cache-autopilot-${engine}-settings-${new Date().toISOString().slice(0, 10)}.json`;
            saveBlob(
                new Blob([JSON.stringify(snapshot, null, 2), "\n"], { type: "application/json" }),
                typeof filename === "string" && filename !== "" ? filename : fallback,
            );
        } catch (err) {
            setError(err?.message || __("Could not export the settings.", "cache-autopilot"));
        } finally {
            setPending("");
        }
    };

    return (
        <div className='ekesto-support-debug__row'>
            <div>
                <h3>{__("Export Settings", "cache-autopilot")}</h3>
                <p className='ekesto-support-debug__description'>
                    {__("Downloads saved settings as JSON for support.", "cache-autopilot")}
                </p>
            </div>
            <div>
                {error && (
                    <Notice status='error' onDismiss={() => setError("")}>
                        {error}
                    </Notice>
                )}
                <div className='ekesto-support-debug__actions'>
                    {exportsConfig.invalidatorSettingsPath && (
                        <Button
                            variant='secondary'
                            size='compact'
                            disabled={Boolean(pending)}
                            isBusy={pending === "cache-invalidator"}
                            onClick={() => download(exportsConfig.invalidatorSettingsPath, "cache-invalidator")}
                        >
                            {__("Cache Invalidator", "cache-autopilot")}
                        </Button>
                    )}
                    {exportsConfig.warmupSettingsPath && (
                        <Button
                            variant='secondary'
                            size='compact'
                            disabled={Boolean(pending)}
                            isBusy={pending === "cache-warmup"}
                            onClick={() => download(exportsConfig.warmupSettingsPath, "cache-warmup")}
                        >
                            {__("Cache Warmup", "cache-autopilot")}
                        </Button>
                    )}
                </div>
            </div>
        </div>
    );
}

function WarmupLogExportRow({ config }) {
    const [scope, setScope] = useState("last");
    const [limit, setLimit] = useState("10");
    const [invalidLimit, setInvalidLimit] = useState(false);

    const handleSubmit = (event) => {
        if (scope === "last" && (!/^[1-9][0-9]*$/.test(limit) || !Number.isSafeInteger(Number(limit)))) {
            event.preventDefault();
            setInvalidLimit(true);
            event.currentTarget.elements.namedItem("log_limit")?.focus();
        }
    };

    return (
        <div className='ekesto-support-debug__row'>
            <div>
                <h3>{__("Export Warmup Log", "cache-autopilot")}</h3>
                <p className='ekesto-support-debug__description'>
                    {__(
                        "Downloads a CSV with full run details, including URLs.",
                        "cache-autopilot",
                    )}
                </p>
            </div>
            <form
                className='ekesto-support-debug__log-export-form'
                action={config.url}
                method='post'
                onSubmit={handleSubmit}
            >
                <input type='hidden' name='action' value={config.action} />
                <input type='hidden' name='_wpnonce' value={config.nonce} />
                <input type='hidden' name='log_scope' value={scope} />
                <RadioControl
                    label={__("Rows to export", "cache-autopilot")}
                    hideLabelFromVision
                    selected={scope}
                    options={[
                        {
                            label: __("All retained rows", "cache-autopilot"),
                            value: "all",
                        },
                        {
                            label: __("Last X rows", "cache-autopilot"),
                            value: "last",
                        },
                    ]}
                    onChange={(value) => {
                        setScope(value);
                        setInvalidLimit(false);
                    }}
                />
                {scope === "last" && (
                    <div className='ekesto-support-debug__limit'>
                        <TextControl
                            __next40pxDefaultSize
                            label={__("Number of rows", "cache-autopilot")}
                            name='log_limit'
                            inputMode='numeric'
                            maxLength={16}
                            value={limit}
                            aria-invalid={invalidLimit}
                            help={
                                invalidLimit
                                    ? __(
                                          "Enter a positive whole number of rows.",
                                          "cache-autopilot",
                                      )
                                    : undefined
                            }
                            onMouseDown={(event) => {
                                const input = event.currentTarget;
                                if (event.button === 0 && input.ownerDocument.activeElement !== input) {
                                    // Keep the first click from collapsing the focus selection to a caret.
                                    event.preventDefault();
                                    input.focus();
                                }
                            }}
                            onFocus={(event) => event.currentTarget.select()}
                            onChange={(value) => {
                                setLimit(value);
                                setInvalidLimit(false);
                            }}
                        />
                    </div>
                )}
                <Button variant='secondary' size='compact' type='submit'>
                    {__("Download", "cache-autopilot")}
                </Button>
            </form>
        </div>
    );
}
