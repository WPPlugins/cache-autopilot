import { __, sprintf } from "@wordpress/i18n";
import { Notice } from "@wordpress/components";
import CustomSection from "../components/CustomSection";
import PropagationPanel from "../components/PropagationPanel";
import PageTargetsSelector from "../components/PageTargetsSelector";
import PostTypeExpansionSection from "../components/PostTypeExpansionSection";
import {
    NextNumberControl,
    NextToggleControl,
} from "../components/NextControls";
import { isFullFlushTargetMode } from "../utils/targetMode";
import { DATE_ARCHIVES_SUPPORTED, PERMALINKS_URL } from "../config";

import { ContentRelationshipsSectionSlot } from "@cache-autopilot/invalidator-settings-feature-panels";

const CACHE_INVALIDATOR_DOCS_URL =
    "https://wpcacheautopilot.com/docs/cache-invalidator/";

const POST_TYPE_PANEL_HELP_URLS = {
    targetPages: `${CACHE_INVALIDATOR_DOCS_URL}#target-pages`,
    postTypeArchiveTarget: `${CACHE_INVALIDATOR_DOCS_URL}#post-type-archive`,
    taxonomyArchives: `${CACHE_INVALIDATOR_DOCS_URL}#taxonomy-archives`,
    taxonomyBehavior: `${CACHE_INVALIDATOR_DOCS_URL}#taxonomy-behavior`,
    dateArchives: `${CACHE_INVALIDATOR_DOCS_URL}#date-archives`,
};

function hasExistingPostTypeSelection(selectedPostTypes, allPostTypes) {
    if (!Array.isArray(selectedPostTypes) || selectedPostTypes.length === 0) {
        return false;
    }

    const availablePostTypes = new Set(Object.keys(allPostTypes || {}));
    return selectedPostTypes.some((postType) =>
        availablePostTypes.has(`${postType || ""}`.trim()),
    );
}

export default function PostTypeTab({
    postTypeKey,
    postType,
    postTypeLabel,
    settings,
    availablePages,
    pageSelectionMeta,
    postTypeCatalog,
    publicPostTypes,
    includeNonPublicPostTypes = false,
    onIncludeNonPublicPostTypesChange,
    onUpdate,
    propagation,
    onPropagationChange,
}) {
    const isFullFlushMode = isFullFlushTargetMode(settings.target_mode);
    const isNonPublic = !!postType && !postType.public;
    const hasDateArchiveLevel =
        settings.date_archive_year_enabled !== false ||
        settings.date_archive_month_enabled !== false ||
        settings.date_archive_day_enabled !== false;
    const selectedRelationships = Array.isArray(settings.relationships)
        ? settings.relationships
        : [];
    const selectedExpandPostTypes = Array.isArray(settings.expand_post_types)
        ? settings.expand_post_types
        : [];
    const shouldOpenPostTypeExpansion = hasExistingPostTypeSelection(
        selectedExpandPostTypes,
        publicPostTypes,
    );

    const handleRelationshipsChange = (relationships) => {
        onUpdate({
            ...settings,
            relationships,
        });
    };

    const handleExpandPostTypesChange = (expandPostTypes) => {
        onUpdate({
            ...settings,
            expand_post_types: expandPostTypes,
        });
    };

    const handleTagsEnabledChange = (tagsEnabled) => {
        onUpdate({
            ...settings,
            tags_enabled: !!tagsEnabled,
        });
    };

    return (
        <>
            {isNonPublic && (
                <Notice status='info' isDismissible={false}>
                    {__(
                        "This post type does not provide public URLs. It can only trigger invalidation for selected target pages.",
                        "cache-autopilot",
                    )}
                </Notice>
            )}

            <CustomSection
                title={__("Target Pages", "cache-autopilot")}
                helpUrl={POST_TYPE_PANEL_HELP_URLS.targetPages}
            >
                <p className='ekesto-section-description'>
                    {sprintf(
                        __(
                            "Choose which pages should be invalidated when %s content changes.",
                            "cache-autopilot",
                        ),
                        postTypeLabel || postTypeKey,
                    )}
                </p>

                <PageTargetsSelector
                    idBase={`post-type-${postTypeKey}`}
                    availablePages={availablePages}
                    pageSelectionMeta={pageSelectionMeta}
                    targetMode={settings.target_mode || "selected"}
                    includeFullFlush={true}
                    selectedIds={settings.target_page_ids || []}
                    onTargetModeChange={(targetMode) =>
                        onUpdate({
                            ...settings,
                            target_mode: targetMode,
                        })
                    }
                    onSelectedIdsChange={(targetPageIds) =>
                        onUpdate({
                            ...settings,
                            target_page_ids: targetPageIds,
                        })
                    }
                />
            </CustomSection>

            {!isFullFlushMode && (
                <ContentRelationshipsSectionSlot
                    postTypeCatalog={postTypeCatalog}
                    relationships={selectedRelationships}
                    onChange={handleRelationshipsChange}
                    includeNonPublicPostTypes={includeNonPublicPostTypes}
                    onIncludeNonPublicPostTypesChange={
                        onIncludeNonPublicPostTypesChange
                    }
                />
            )}

            {!isFullFlushMode && !isNonPublic && (
                <PostTypeExpansionSection
                    initialOpen={shouldOpenPostTypeExpansion}
                    postTypeCatalog={publicPostTypes}
                    selectedPostTypes={selectedExpandPostTypes}
                    onChange={handleExpandPostTypesChange}
                />
            )}

            {!isNonPublic && !isFullFlushMode && (
                <CustomSection
                    title={__("Post Type Archive", "cache-autopilot")}
                    helpUrl={POST_TYPE_PANEL_HELP_URLS.postTypeArchiveTarget}
                >
                    <NextToggleControl
                        label={__(
                            "Refresh post type archive",
                            "cache-autopilot",
                        )}
                        help={__(
                            "Refresh this post type’s archive when this post type contributes to invalidation.",
                            "cache-autopilot",
                        )}
                        checked={!!settings.archives_enabled}
                        onChange={(value) => {
                            onUpdate({
                                ...settings,
                                archives_enabled: !!value,
                            });
                        }}
                    />

                    {!!settings.archives_enabled && (
                        <>
                            <NextToggleControl
                                label={__(
                                    "Include paginated pages",
                                    "cache-autopilot",
                                )}
                                help={__(
                                    "Refresh additional paginated archive pages.",
                                    "cache-autopilot",
                                )}
                                checked={
                                    settings.post_type_archive_pagination_depth !==
                                    null
                                }
                                onChange={(value) =>
                                    onUpdate({
                                        ...settings,
                                        post_type_archive_pagination_depth:
                                            value ? 2 : null,
                                    })
                                }
                            />

                            {settings.post_type_archive_pagination_depth !==
                                null && (
                                <NextNumberControl
                                    className='ekesto-number-control'
                                    label={__(
                                        "Pagination depth",
                                        "cache-autopilot",
                                    )}
                                    value={
                                        settings.post_type_archive_pagination_depth
                                    }
                                    min={1}
                                    max={10}
                                    onChange={(value) =>
                                        onUpdate({
                                            ...settings,
                                            post_type_archive_pagination_depth:
                                                Number(value),
                                        })
                                    }
                                />
                            )}
                        </>
                    )}
                </CustomSection>
            )}

            {!isNonPublic && !isFullFlushMode && (
                <CustomSection
                    title={__("Taxonomy Archives", "cache-autopilot")}
                    helpUrl={POST_TYPE_PANEL_HELP_URLS.taxonomyArchives}
                >
                    <NextToggleControl
                        label={__(
                            "Refresh taxonomy archives",
                            "cache-autopilot",
                        )}
                        help={__(
                            "Refresh category and tag archives when this post type changes. Tag archives require 'Include tags' under 'Taxonomy Behavior'.",
                            "cache-autopilot",
                        )}
                        checked={!!settings.taxonomy_archives_enabled}
                        onChange={(value) => {
                            onUpdate({
                                ...settings,
                                taxonomy_archives_enabled: !!value,
                            });
                        }}
                    />

                    {!!settings.taxonomy_archives_enabled && (
                        <>
                            <NextToggleControl
                                label={__(
                                    "Include paginated pages",
                                    "cache-autopilot",
                                )}
                                help={__(
                                    "Refresh additional paginated archive pages.",
                                    "cache-autopilot",
                                )}
                                checked={
                                    settings.taxonomy_archive_pagination_depth !==
                                    null
                                }
                                onChange={(value) =>
                                    onUpdate({
                                        ...settings,
                                        taxonomy_archive_pagination_depth: value
                                            ? 2
                                            : null,
                                    })
                                }
                            />

                            {settings.taxonomy_archive_pagination_depth !==
                                null && (
                                <NextNumberControl
                                    className='ekesto-number-control'
                                    label={__(
                                        "Pagination depth",
                                        "cache-autopilot",
                                    )}
                                    value={
                                        settings.taxonomy_archive_pagination_depth
                                    }
                                    min={1}
                                    max={10}
                                    onChange={(value) =>
                                        onUpdate({
                                            ...settings,
                                            taxonomy_archive_pagination_depth:
                                                Number(value),
                                        })
                                    }
                                />
                            )}
                        </>
                    )}
                </CustomSection>
            )}

            {!isFullFlushMode && !isNonPublic && (
                <CustomSection
                    title={__("Taxonomy Behavior", "cache-autopilot")}
                    helpUrl={POST_TYPE_PANEL_HELP_URLS.taxonomyBehavior}
                >
                    {propagation && onPropagationChange && (
                        <PropagationPanel
                            propagation={propagation}
                            onChange={onPropagationChange}
                            tagsEnabled={!!settings.tags_enabled}
                            onTagsEnabledChange={handleTagsEnabledChange}
                            disabled={isFullFlushMode}
                        />
                    )}
                </CustomSection>
            )}

            {!isNonPublic && postTypeKey === "post" && (
                <CustomSection
                    title={__("Date Archives", "cache-autopilot")}
                    helpUrl={POST_TYPE_PANEL_HELP_URLS.dateArchives}
                >
                    <NextToggleControl
                        label={__("Refresh date archives", "cache-autopilot")}
                        help={__(
                            "Refresh selected date archive levels when Posts change and include them in full warmups.",
                            "cache-autopilot",
                        )}
                        checked={!!settings.date_archives_enabled}
                        disabled={!DATE_ARCHIVES_SUPPORTED}
                        onChange={(value) => {
                            onUpdate({
                                ...settings,
                                date_archives_enabled: !!value,
                            });
                        }}
                    />

                    {!!settings.date_archives_enabled &&
                        DATE_ARCHIVES_SUPPORTED && (
                            <>
                                <div className='ekesto-custom-label'>
                                    {__(
                                        "Date archive levels",
                                        "cache-autopilot",
                                    )}
                                </div>
                                {[
                                    [
                                        "date_archive_year_enabled",
                                        __("Year", "cache-autopilot"),
                                    ],
                                    [
                                        "date_archive_month_enabled",
                                        __("Month", "cache-autopilot"),
                                    ],
                                    [
                                        "date_archive_day_enabled",
                                        __("Day", "cache-autopilot"),
                                    ],
                                ].map(([key, label]) => (
                                    <NextToggleControl
                                        key={key}
                                        label={label}
                                        checked={settings[key] !== false}
                                        onChange={(value) =>
                                            onUpdate({
                                                ...settings,
                                                [key]: !!value,
                                            })
                                        }
                                    />
                                ))}
                            </>
                        )}

                    {!!settings.date_archives_enabled &&
                        !hasDateArchiveLevel && (
                            <Notice status='warning' isDismissible={false}>
                                <strong>
                                    {__(
                                        "No date archive levels selected.",
                                        "cache-autopilot",
                                    )}
                                </strong>
                                <div>
                                    {__(
                                        "Select at least one level to refresh date archives.",
                                        "cache-autopilot",
                                    )}
                                </div>
                            </Notice>
                        )}

                    {!!settings.date_archives_enabled &&
                        DATE_ARCHIVES_SUPPORTED && (
                            <>
                                {hasDateArchiveLevel && (
                                    <div className='ekesto-custom-label'>
                                        {__("Pagination", "cache-autopilot")}
                                    </div>
                                )}

                                {hasDateArchiveLevel && (
                                    <NextToggleControl
                                        label={__(
                                            "Include paginated pages",
                                            "cache-autopilot",
                                        )}
                                        help={__(
                                            "Refresh additional paginated archive pages.",
                                            "cache-autopilot",
                                        )}
                                        checked={
                                            settings.date_archive_pagination_depth !==
                                            null
                                        }
                                        onChange={(value) =>
                                            onUpdate({
                                                ...settings,
                                                date_archive_pagination_depth:
                                                    value ? 2 : null,
                                            })
                                        }
                                    />
                                )}

                                {hasDateArchiveLevel &&
                                    settings.date_archive_pagination_depth !==
                                        null && (
                                        <NextNumberControl
                                            className='ekesto-number-control'
                                            label={__(
                                                "Depth",
                                                "cache-autopilot",
                                            )}
                                            value={
                                                settings.date_archive_pagination_depth
                                            }
                                            min={1}
                                            max={10}
                                            onChange={(value) =>
                                                onUpdate({
                                                    ...settings,
                                                    date_archive_pagination_depth:
                                                        Number(value),
                                                })
                                            }
                                        />
                                    )}
                            </>
                        )}

                    {!DATE_ARCHIVES_SUPPORTED && (
                        <Notice status='warning' isDismissible={false}>
                            <strong>
                                {__(
                                    "Date archives require pretty permalinks.",
                                    "cache-autopilot",
                                )}
                            </strong>{" "}
                            {__(
                                "Set a permalink structure under",
                                "cache-autopilot",
                            )}{" "}
                            <a href={PERMALINKS_URL}>
                                {__("Settings → Permalinks", "cache-autopilot")}
                            </a>{" "}
                            {__(
                                "to enable date archive refresh.",
                                "cache-autopilot",
                            )}
                        </Notice>
                    )}
                </CustomSection>
            )}
        </>
    );
}
