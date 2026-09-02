import { __ } from '@wordpress/i18n';

import CustomSection from './CustomSection';
import PostTypeVisibilityChecklist from './PostTypeVisibilityChecklist';

const CACHE_INVALIDATOR_DOCS_URL =
	'https://wpcacheautopilot.com/docs/cache-invalidator/';

/**
 * Shared Additional Singular Post Types settings section.
 *
 * @param {Object}   props                   Component properties.
 * @param {boolean}  props.initialOpen       Whether the section starts open.
 * @param {Function} props.onChange          Selection-change callback.
 * @param {Object}   props.postTypeCatalog   Selectable public post types.
 * @param {string[]} props.selectedPostTypes Selected post-type slugs.
 * @return {Object} Settings section.
 */
export default function PostTypeExpansionSection( props ) {
	const {
		initialOpen = false,
		onChange = () => {},
		postTypeCatalog,
		selectedPostTypes,
	} = props;

	return (
		<CustomSection
			title={ __( 'Additional Singular Post Types', 'cache-autopilot' ) }
			helpUrl={ `${ CACHE_INVALIDATOR_DOCS_URL }#additional-singular-post-types` }
			collapsible={ true }
			initialOpen={ initialOpen }
		>
			<PostTypeVisibilityChecklist
				postTypeCatalog={ postTypeCatalog }
				selectedPostTypes={ selectedPostTypes }
				onTogglePostType={ ( postType, checked ) => {
					const selected = new Set(
						Array.isArray( selectedPostTypes )
							? selectedPostTypes
									.map( ( value ) =>
										`${ value || '' }`.trim()
									)
									.filter( ( value ) => value !== '' )
							: []
					);

					if ( checked ) {
						selected.add( postType );
					} else {
						selected.delete( postType );
					}

					onChange( Array.from( selected ) );
				} }
				helperText={ __(
					'Select post types whose singular pages are always invalidated when this post type changes, without checking relationships.',
					'cache-autopilot'
				) }
				emptyMessage={ __(
					'No post types available.',
					'cache-autopilot'
				) }
				classNamePrefix="eci-relationships-panel"
			/>
		</CustomSection>
	);
}
