import classNames from 'classnames';
import styles from './styles.module.css';

/**
 * Equal-width segmented tab control (analytics design, Figma 57:5566): tabs sit
 * in a rounded track and the active one is raised on a white card.
 *
 * @param {Object}   props
 * @param {Array}    props.tabs        [{ key, label }]
 * @param {string}   props.activeKey   currently selected tab key
 * @param {Function} props.onSelect    (key) => void
 * @param {string}   props.label       accessible tablist label
 * @param {string}   [props.size]      'lg' (default, full-width), 'sm' (compact
 *                                     — e.g. the Traffic Activity toggle) or 'md'
 *                                     (the compact look 40px tall, filling its
 *                                     container — Login Security's settings rows)
 * @param {boolean}  [props.fit]       size the track + tabs to their content
 *                                     instead of stretching to fill the width
 *                                     (e.g. the Cached Requests Breakdown toggle)
 * @param {boolean}  [props.stretch]   compact size spanning the full width with
 *                                     equal tabs (instead of the fixed 242px)
 * @param {boolean}  [props.page]      page tabs: equal tabs edge to edge across the
 *                                     track (Analytics header)
 * @param {boolean}  [props.inset]     with `page`: the track 4px in from every side
 *                                     around 40px tabs 4px apart (Caching header)
 * @param {boolean}  [props.tight]     no gap between the tabs and 24px of side
 *                                     space per tab, the inactive labels kept
 *                                     secondary (Login Security → Activity's
 *                                     status filter)
 * @param {boolean}  [props.flush]     Caching Overview's card-header switcher: the
 *                                     `tight` spacing with every label primary
 * @param {boolean}  [props.disabled]  every tab inert and dimmed (a write in
 *                                     flight, a value not read yet)
 * @param {string}   [props.className]
 */
export const SegmentedTabs = ( {
	tabs = [],
	activeKey,
	onSelect,
	label = 'Page tabs',
	size = 'lg',
	fit = false,
	stretch = false,
	page = false,
	inset = false,
	tight = false,
	flush = false,
	disabled = false,
	className,
} ) => {
	const md = size === 'md';
	// `md` is the compact look, taller and as wide as its container.
	const sm = size === 'sm' || md;

	return (
		<div
			className={ classNames(
				styles.tabs,
				sm && styles.tabsSm,
				md && styles.tabsMd,
				fit && styles.tabsFit,
				stretch && styles.tabsStretch,
				page && styles.tabsPage,
				page && inset && styles.tabsInset,
				// `flush` is the tight spacing plus its own label colour.
				( tight || flush ) && styles.tabsTight,
				flush && styles.tabsFlush,
				disabled && styles.tabsDisabled,
				className
			) }
			role="tablist"
			aria-label={ label }
		>
			{ tabs.map( ( tab ) => {
				const active = activeKey === tab.key;
				return (
					<button
						key={ tab.key }
						type="button"
						role="tab"
						aria-selected={ active }
						className={ classNames(
							styles.tab,
							sm && styles.tabSm,
							md && styles.tabMd,
							fit && styles.tabFit,
							page && styles.tabPage,
							active && styles.tabActive,
							sm && active && styles.tabActiveSm
						) }
						disabled={ disabled || undefined }
						onClick={ () => onSelect( tab.key ) }
					>
						{ tab.label }
					</button>
				);
			} ) }
		</div>
	);
};
