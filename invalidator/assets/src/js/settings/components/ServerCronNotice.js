import { ExternalLink, Flex, Notice } from "@wordpress/components";
import { __ } from "@wordpress/i18n";

export default function ServerCronNotice({ className }) {
    return (
        <Notice status='warning' isDismissible={false} className={className}>
            <Flex gap={2} wrap justify='flex-start' align='baseline'>
                <span>
                    {__(
                        "WP-Cron is disabled. Ensure a server cron is configured.",
                        "cache-autopilot",
                    )}
                </span>
                <span>
                    <ExternalLink href='https://wpcacheautopilot.com/docs/troubleshooting/?utm_source=chatgpt.com#setting-up-a-server-side-cron-job'>
                        {__("Learn more", "cache-autopilot")}
                    </ExternalLink>.
                </span>
            </Flex>
        </Notice>
    );
}
