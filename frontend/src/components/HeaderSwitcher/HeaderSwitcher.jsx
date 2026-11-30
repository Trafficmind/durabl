import { SegmentedTabs } from 'components/SegmentedTabs';

/**
 * The view switcher in a card header (Figma): the compact segmented control,
 * 36px tall and hugging its labels — so a two-tab and a five-tab switcher sit
 * beside a HeaderSelect at the same height. `stretch` spans the full width
 * instead (a switcher heading the card body, e.g. Performance Breakdown).
 *
 * @param {Object}   props
 * @param {Array}    props.tabs      `{ key, label }[]`
 * @param {*}        props.activeKey selected tab key
 * @param {Function} props.onSelect  `(key) => void`
 * @param {string}   props.label     accessible tablist label
 * @param {boolean}  [props.stretch] equal tabs across the full width
 * @param {boolean}  [props.tight]   no gap between the tabs, the inactive labels
 *                                   secondary (Login Security → Activity)
 * @param {boolean}  [props.flush]   the newer card headers' switcher (Caching
 *                                   Overview): no gap, every label primary
 */
export const HeaderSwitcher = ( {
	tabs,
	activeKey,
	onSelect,
	label,
	stretch = false,
	tight = false,
	flush = false,
} ) => (
	<SegmentedTabs
		size="sm"
		fit={ ! stretch }
		stretch={ stretch }
		tight={ tight }
		flush={ flush }
		tabs={ tabs }
		activeKey={ activeKey }
		onSelect={ onSelect }
		label={ label }
	/>
);
