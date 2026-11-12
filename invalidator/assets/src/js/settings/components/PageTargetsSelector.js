import { __, sprintf } from "@wordpress/i18n";
import { useEffect, useMemo, useRef, useState } from "@wordpress/element";
import { Button, CheckboxControl, Modal, RadioControl } from "@wordpress/components";
import { close } from "@wordpress/icons";

import PageSelectionTable from "./PageSelectionTable";
import SelectedPagesSummary from "./SelectedPagesSummary";
import { fuzzySearchPages } from "../utils/fuzzyPageSearch";
import {
    TARGET_MODE_ALL,
    TARGET_MODE_FULL_FLUSH,
    TARGET_MODE_SELECTED,
    normalizeTargetMode,
} from "../utils/targetMode";

function normalizePageId(value) {
    const parsed = Number.parseInt(value, 10);
    return Number.isFinite(parsed) && parsed > 0 ? parsed : null;
}

function normalizePageIdList(values) {
    if (!Array.isArray(values)) {
        return [];
    }

    const seen = new Set();
    values.forEach((value) => {
        const normalized = normalizePageId(value);
        if (normalized !== null) {
            seen.add(normalized);
        }
    });

    return [...seen];
}

export default function PageTargetsSelector({
    idBase,
    availablePages,
    pageSelectionMeta = {},
    targetMode = "selected",
    selectedIds,
    onTargetModeChange,
    onSelectedIdsChange,
    hideTargetModeControl = false,
}) {
    const [isModalOpen, setIsModalOpen] = useState(false);
    const [searchTerm, setSearchTerm] = useState("");
    const [showSelectedOnly, setShowSelectedOnly] = useState(false);
    const [draftSelectedIds, setDraftSelectedIds] = useState([]);
    const [lockedHeightPx, setLockedHeightPx] = useState(null);
    const modalContentRef = useRef(null);
    const searchInputRef = useRef(null);

    const normalizedSelectedIds = useMemo(
        () => normalizePageIdList(selectedIds),
        [selectedIds],
    );
    const mode = normalizeTargetMode(targetMode);
    const pageLimit = Number(pageSelectionMeta?.limit) || 0;
    const totalPages = Number(pageSelectionMeta?.total) || 0;
    const isTruncated = Boolean(pageSelectionMeta?.is_truncated);

    const openModal = () => {
        setDraftSelectedIds([...normalizedSelectedIds]);
        setSearchTerm("");
        setShowSelectedOnly(false);
        setLockedHeightPx(null);
        setIsModalOpen(true);
    };

    const closeModal = () => {
        setLockedHeightPx(null);
        setIsModalOpen(false);
    };

    useEffect(() => {
        if (!isModalOpen) {
            return undefined;
        }

        const frameId = window.requestAnimationFrame(() => {
            const contentElement = modalContentRef.current;
            if (!contentElement) {
                return;
            }

            const measuredHeight = Math.round(
                contentElement.getBoundingClientRect().height,
            );
            if (measuredHeight > 0) {
                setLockedHeightPx(measuredHeight);
            }
        });

        const handleResize = () => {
            setLockedHeightPx(null);
        };

        const handleKeyDown = (event) => {
            const searchInput = searchInputRef.current;
            if (
                event.shiftKey &&
                event.key === "F" &&
                !event.altKey &&
                !event.ctrlKey &&
                !event.metaKey &&
                searchInput
            ) {
                event.preventDefault();
                searchInput.focus();
                searchInput.select();
            }
        };

        window.addEventListener("resize", handleResize);
        document.addEventListener("keydown", handleKeyDown);

        return () => {
            window.cancelAnimationFrame(frameId);
            window.removeEventListener("resize", handleResize);
            document.removeEventListener("keydown", handleKeyDown);
        };
    }, [isModalOpen]);

    const searchResults = useMemo(
        () => fuzzySearchPages(availablePages, searchTerm),
        [availablePages, searchTerm],
    );
    const draftSelectedIdSet = useMemo(
        () => new Set(draftSelectedIds),
        [draftSelectedIds],
    );
    const filteredPageRows = useMemo(
        () =>
            showSelectedOnly
                ? searchResults.filter(({ page }) =>
                      draftSelectedIdSet.has(normalizePageId(page.id)),
                  )
                : searchResults,
        [searchResults, showSelectedOnly, draftSelectedIdSet],
    );

    const filteredPages = filteredPageRows.map(({ page }) => page);

    const highlightsByPageId = useMemo(() => {
        const map = new Map();
        filteredPageRows.forEach(({ page, highlights }) => {
            if (highlights) {
                const pageId = normalizePageId(page?.id);
                if (pageId !== null) {
                    map.set(pageId, highlights);
                }
            }
        });
        return map;
    }, [filteredPageRows]);

    const availablePageIdSet = useMemo(
        () =>
            new Set(
                (availablePages || [])
                    .map((page) => normalizePageId(page?.id))
                    .filter((pageId) => pageId !== null),
            ),
        [availablePages],
    );

    const visibleIds = filteredPages
        .map((page) => normalizePageId(page?.id))
        .filter((pageId) => pageId !== null);
    const visibleSelectedCount = visibleIds.filter((id) =>
        draftSelectedIdSet.has(id),
    ).length;
    const allSelected =
        visibleIds.length > 0 && visibleSelectedCount === visibleIds.length;
    const someSelected =
        visibleSelectedCount > 0 && visibleSelectedCount < visibleIds.length;
    let emptyMessage = __("No pages found on this site.", "cache-autopilot");
    if (showSelectedOnly && draftSelectedIds.length === 0) {
        emptyMessage = __("No pages selected.", "cache-autopilot");
    } else if (searchTerm.trim()) {
        emptyMessage = showSelectedOnly
            ? __("No selected pages match your search.", "cache-autopilot")
            : __("No pages match your search.", "cache-autopilot");
    } else if (showSelectedOnly) {
        emptyMessage = __("None of the selected pages are in this list.", "cache-autopilot");
    }

    return (
        <div className='eci-page-targets'>
            {!hideTargetModeControl && (
                <RadioControl
                    label={__("Target mode", "cache-autopilot")}
                    selected={mode}
                    onChange={onTargetModeChange}
                    options={[
                        {
                            value: TARGET_MODE_ALL,
                            label: __("All pages", "cache-autopilot"),
                        },
                        {
                            value: TARGET_MODE_SELECTED,
                            label: __("Selected pages", "cache-autopilot"),
                        },
                        {
                            value: TARGET_MODE_FULL_FLUSH,
                            label: __("Purge all cache", "cache-autopilot"),
                        },
                    ]}
                />
            )}

            {mode === TARGET_MODE_ALL ? (
                <p className='ekesto-section-description is-italic is-small mt-md'>
                    {__("All published pages will be invalidated.", "cache-autopilot")}
                </p>
            ) : mode === TARGET_MODE_FULL_FLUSH ? (
                <p className='ekesto-section-description is-italic is-small mt-md'>
                    {__(
                        "Runs a full cache purge for this post type tab. Can be resource-intensive on large sites.",
                        "cache-autopilot",
                    )}
                </p>
            ) : (
                <>
                    {isTruncated && pageLimit > 0 && (
                        <p className='ekesto-section-description is-small is-italic mt-sm'>
                            {totalPages > 0
                                ? sprintf(
                                      __(
                                          "%1$d selectable pages available.",
                                          "cache-autopilot",
                                      ),
                                      totalPages,
                                  )
                                : sprintf(
                                      __(
                                          "Showing first %d selectable pages.",
                                          "cache-autopilot",
                                      ),
                                      pageLimit,
                                  )}
                        </p>
                    )}
                    <SelectedPagesSummary
                        selectedIds={normalizedSelectedIds}
                        availablePages={availablePages}
                        isTruncated={isTruncated}
                    />
                    <div className='mt-lg'>
                        <Button variant='secondary' onClick={openModal}>
                            {__("Select pages", "cache-autopilot")}
                        </Button>
                    </div>
                </>
            )}

            {isModalOpen && (
                <Modal
                    className='ekesto-settings-modal ekesto-settings-modal--wide ekesto-settings-modal--page-selector'
                    title={__("Select pages", "cache-autopilot")}
                    onRequestClose={closeModal}
                    shouldCloseOnEsc={false}
                    shouldCloseOnClickOutside={false}
                >
                    <div
                        ref={modalContentRef}
                        className={`ekesto-settings-modal__content${
                            lockedHeightPx !== null
                                ? " ekesto-settings-modal__content--height-locked"
                                : ""
                        }`}
                        style={
                            lockedHeightPx !== null
                                ? {
                                      "--eci-page-selector-modal-height": `${lockedHeightPx}px`,
                                  }
                                : undefined
                        }
                    >
                        <div className='eci-page-selector-toolbar'>
                            <div className='eci-page-selector-toolbar__search'>
                                <input
                                    ref={searchInputRef}
                                    type='text'
                                    aria-label={__("Search pages", "cache-autopilot")}
                                    aria-keyshortcuts='Shift+F'
                                    placeholder={__("Search (Shift + F)", "cache-autopilot")}
                                    value={searchTerm}
                                    onChange={(event) => setSearchTerm(event.target.value)}
                                />
                                {searchTerm !== "" && (
                                    <Button
                                        className='eci-page-selector-toolbar__clear-search'
                                        type='button'
                                        size='compact'
                                        icon={close}
                                        iconSize={16}
                                        label={__("Clear search", "cache-autopilot")}
                                        onClick={() => {
                                            setSearchTerm("");
                                            searchInputRef.current?.focus();
                                        }}
                                    />
                                )}
                            </div>
                            <CheckboxControl
                                label={__("Show only selected pages", "cache-autopilot")}
                                checked={showSelectedOnly}
                                onChange={setShowSelectedOnly}
                                __nextHasNoMarginBottom
                            />
                            <Button
                                type='button'
                                variant='secondary'
                                isDestructive
                                disabled={draftSelectedIds.length === 0}
                                onClick={() => setDraftSelectedIds([])}
                            >
                                {__("Clear selection", "cache-autopilot")}
                            </Button>
                        </div>
                        <div className='ekesto-settings-modal__body'>
                            <PageSelectionTable
                                pages={filteredPages}
                                emptyMessage={emptyMessage}
                                selectedIds={draftSelectedIds}
                                allSelected={allSelected}
                                someSelected={someSelected}
                                highlightByPageId={highlightsByPageId}
                                onToggle={(pageId, isChecked) => {
                                    const normalizedPageId =
                                        normalizePageId(pageId);
                                    if (normalizedPageId === null) {
                                        return;
                                    }

                                    const nextIds = isChecked
                                        ? [
                                              ...draftSelectedIds,
                                              normalizedPageId,
                                          ]
                                        : draftSelectedIds.filter(
                                              (id) => id !== normalizedPageId,
                                          );
                                    setDraftSelectedIds(
                                        normalizePageIdList(nextIds),
                                    );
                                }}
                                onSelectAll={(isChecked) => {
                                    const nextIds = isChecked
                                        ? [
                                              ...new Set([
                                                  ...draftSelectedIds,
                                                  ...visibleIds,
                                              ]),
                                          ]
                                        : draftSelectedIds.filter(
                                              (id) => !visibleIds.includes(id),
                                          );
                                    setDraftSelectedIds(
                                        normalizePageIdList(nextIds),
                                    );
                                }}
                            />
                        </div>

                        <div className='ekesto-settings-modal__actions'>
                            <Button variant='secondary' onClick={closeModal}>
                                {__("Cancel", "cache-autopilot")}
                            </Button>
                            <Button
                                variant='primary'
                                onClick={() => {
                                    const normalizedDraftSelectedIds =
                                        normalizePageIdList(draftSelectedIds);
                                    const nextSelectedIds = isTruncated
                                        ? normalizedDraftSelectedIds
                                        : normalizedDraftSelectedIds.filter(
                                              (id) =>
                                                  availablePageIdSet.has(id),
                                          );

                                    onSelectedIdsChange(nextSelectedIds);
                                    closeModal();
                                }}
                            >
                                {__("Save", "cache-autopilot")}
                            </Button>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
