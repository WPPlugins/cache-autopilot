import { CheckboxControl } from "@wordpress/components";
import { useMemo } from "@wordpress/element";
import { __ } from "@wordpress/i18n";
import PageRow from "./PageRow";


/**
 * Custom 4-column table: checkbox | title | URL | status (no ID column).
 */
export default function PageSelectionTable({
    pages,
    emptyMessage,
    selectedIds,
    onToggle,
    allSelected,
    someSelected,
    onSelectAll,
    highlightByPageId,
}) {
    const selectedSet = useMemo(() => new Set(selectedIds), [selectedIds]);

    if (pages.length === 0) {
        return <p role='status' className='eci-table__empty'>{emptyMessage}</p>;
    }

    const selectAllLabel = __("Select/deselect all visible pages", "cache-autopilot");

    return (
        <div className='ekesto-responsive-table-container'>
            <div className='ekesto-responsive-table-inner'>
                <table className='widefat eci-table eci-page-selection-table'>
                    <thead>
                        <tr>
                            <th>
                                <CheckboxControl
                                    checked={allSelected}
                                    indeterminate={someSelected}
                                    onChange={onSelectAll}
                                    aria-label={selectAllLabel}
                                    title={selectAllLabel}
                                    __nextHasNoMarginBottom
                                />
                            </th>
                            <th>{__("Page Title", "cache-autopilot")}</th>
                            <th>{__("URL", "cache-autopilot")}</th>
                            <th>{__("Status", "cache-autopilot")}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {pages.map((page) => (
                            <PageRow
                                key={page.id}
                                page={page}
                                isChecked={selectedSet.has(page.id)}
                                onToggle={onToggle}
                                highlights={highlightByPageId?.get(page.id) || null}
                            />
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
