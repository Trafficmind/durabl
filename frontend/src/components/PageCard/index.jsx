import classNames from 'classnames';
import { forwardRef } from '@wordpress/element';
import styles from './styles.module.css';

// Forwards its ref to the card's root element — what `hooks/useScrollToHash`
// scrolls to, and a node whose `getRootNode()` answers inside a shadow page.
export const PageCard = forwardRef( function PageCard(
	{
		as: Tag = 'section',
		basis,
		title,
		subtitle,
		actions,
		persistentActions,
		persistentActionsLast = false,
		className,
		headClassName,
		actionsClassName,
		contentClassName,
		titleClassName,
		titleContainerClassName,
		subtitleClassName,
		children,
		padding = 'standard',
		// 'lg' sets the larger card title (24px, 8px to the subtitle) some designs
		// give a card heading the page's content — Login Security's cards.
		size = 'md',
		// Line between the header and the content. On for every card; a page
		// header whose content is its tab bar turns it off.
		divided = true,
		// A card inside another card (Visitor Analytics' breakdown cards): a 1px
		// border instead of the raised shadow.
		nested = false,
		// A card drawn inside another card: the bordered, flat `surface` tile
		// instead of a raised card — Caching → Rules' rule cards.
		surface = false,
		// The content starts right under the header's line, with no gap: a list
		// whose rows carry their own padding (`SettingRows` `boxed`, Login
		// Security's settings cards — Figma 11292:100733). The subtitle sits on
		// 20px lines and the corners are 16px.
		flush = false,
		// The 16px corners of the newer designs without `flush`'s layout — the 2FA
		// tab's Sign-in preference (Figma 8750:79980).
		rounded = false,
		topContent,
		// Belongs to the header, under the title block and above the line: a
		// control the design draws as part of the heading.
		headContent,
		// `actions` act on the card's data, so they go while that data could not be
		// read and nothing is left on screen — `unavailable` and not `hasData`, the
		// same condition DataTable applies to its own chrome. `hasData` is the other
		// half, not a redundant one: a failed refetch keeps the last good answer
		// (TanStack holds `data` beside `isError`), and stripping the controls there
		// froze the card on whatever cut was last chosen, with real numbers showing.
		// A caller that does not pass it is treated as empty, which is today's
		// behaviour for every card that shows nothing once its read fails.
		//
		// `persistentActions` always renders: header controls whose effect does not
		// depend on the unread data. What *picks* the read — a view tab, a metric or
		// source select, an items count sent to the server: the verdict follows it,
		// so hiding it stranded the card on the failing branch. And settings
		// toggles, whose state comes from a different query than the card's data.
		// Rendered before `actions` in one row, or after them with
		// `persistentActionsLast` where the design puts the kept control second.
		unavailable = false,
		hasData = false,
		icon,
		iconClass,
		...props
	},
	ref
) {
	const showActions = ! unavailable || hasData;

	return (
		<Tag
			ref={ ref }
			style={ basis ? { flexBasis: basis } : undefined }
			className={ classNames(
				// Plain (non-hashed) marker so `usePrintReport`'s injected
				// stylesheet can target every card by a literal selector —
				// CSS Modules hashes `styles.card` per build.
				'tm-print-card',
				styles.card,
				className,
				styles[ `padding-${ padding }` ],
				'lg' === size && styles.lg,
				nested && styles.nested,
				surface && styles.surface,
				flush && styles.flush,
				rounded && styles.rounded
			) }
			{ ...props }
		>
			{ topContent && topContent }

			{ title && (
				<div
					className={ classNames(
						styles.head,
						headClassName,
						icon && styles.headWithIcon
					) }
				>
					{ icon && (
						<div className={ classNames( styles.icon, iconClass ) }>
							{ icon }
						</div>
					) }
					<div
						className={ classNames(
							styles.titleContainer,
							titleContainerClassName
						) }
					>
						<div
							className={ classNames(
								styles.title,
								titleClassName
							) }
						>
							{ title }
						</div>
						{ subtitle && (
							<div
								className={ classNames(
									styles.subtitle,
									subtitleClassName
								) }
							>
								{ subtitle }
							</div>
						) }
					</div>
					{ ( persistentActions || ( actions && showActions ) ) && (
						<div
							className={ classNames(
								styles.actions,
								actionsClassName
							) }
						>
							{ persistentActions && actions && showActions ? (
								<div className={ styles.actionsRow }>
									{ ! persistentActionsLast &&
										persistentActions }
									{ actions }
									{ persistentActionsLast &&
										persistentActions }
								</div>
							) : (
								persistentActions || ( showActions && actions )
							) }
						</div>
					) }
				</div>
			) }

			{ title && headContent }

			{ /* Its own element rather than a border on the header, so a
			     caller's header class (a width, a padding) cannot shorten or
			     shift it. Only when there is content to separate. */ }
			{ title && divided && children && (
				<div className={ styles.divider } />
			) }

			{ children && (
				<div className={ contentClassName }>{ children }</div>
			) }
		</Tag>
	);
} );
