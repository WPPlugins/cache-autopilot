import { __ } from "@wordpress/i18n";
import cacheAutopilotLogo from "../../../images/ca-logo.svg";

export const getProductBranding = () => ({
    logoAlt: __("Cache Autopilot", "cache-autopilot"),
    logoSrc: cacheAutopilotLogo,
});
