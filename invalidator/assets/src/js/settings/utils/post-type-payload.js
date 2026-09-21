import { normalizePostTypeConfig } from "./normalizers";

export const applyNonPublicPostTypeRestrictions = (settings, postType) => {
    if (!postType || postType.public !== false) {
        return settings;
    }

    return {
        ...settings,
        archives_enabled: false,
        post_type_archive_pagination_depth: null,
        taxonomy_archives_enabled: false,
        taxonomy_archive_pagination_depth: null,
        expand_post_types: [],
        propagation: {
            ...settings.propagation,
            first_publish_single_fanout_enabled: false,
        },
    };
};

export const buildPostTypesPayload = (postTypeSettings, postTypeCatalogBySlug) => {
    const out = {};

    Object.entries(postTypeSettings || {}).forEach(([postType, config]) => {
        const normalizedConfig = applyNonPublicPostTypeRestrictions(
            normalizePostTypeConfig(config),
            postTypeCatalogBySlug[postType],
        );

        out[postType] = {
            ...normalizedConfig,
            date_archives_enabled:
                postType === "post" && !!normalizedConfig.date_archives_enabled,
            date_archive_year_enabled:
                postType === "post" && normalizedConfig.date_archive_year_enabled,
            date_archive_month_enabled:
                postType === "post" && normalizedConfig.date_archive_month_enabled,
            date_archive_day_enabled:
                postType === "post" && normalizedConfig.date_archive_day_enabled,
            date_archive_pagination_depth:
                postType === "post"
                    ? normalizedConfig.date_archive_pagination_depth
                    : null,
        };
    });

    return out;
};
