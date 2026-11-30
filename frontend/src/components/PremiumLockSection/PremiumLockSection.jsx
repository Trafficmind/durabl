import classNames from 'classnames';

import { UpgradePremiumButton } from 'components/UpgradePremiumButton';

import styles from './styles.module.css';

/**
 * A row of cards that belongs to a feature this site is not subscribed to.
 *
 * At rest the row reads as an ordinary card row: its cards stay mounted with
 * their queries disabled and a sample payload in place of data (the cards
 * themselves mark it with a `PremiumBadge`, since nothing else on screen says the
 * numbers are not the site's own). On hover one frosted overlay covers the
 * whole group and names the feature, with the upgrade CTA for `reason`.
 *
 * One overlay per group of cards that share a gate, never one per card — the
 * Dashboard's CDN row was the first of these (Figma 183:10722); the Dashboard's
 * AI bot cards and Analytics' Bandwidth row follow it. The section may itself
 * be a flex item (pass its sizing through `className`); its content stretches
 * to whatever height the section is given.
 *
 * The positioning wrapper sits *outside* the caller's card row, so the overlay
 * is never a flex child of that row (it would become a third child and resize
 * the cards). While locked the content is `inert`: the overlay only catches the
 * pointer on hover, so without it Tab could still reach a control on the sample
 * cards — a control there would send a real write built from sample data.
 *
 * @param {Object}      root0
 * @param {boolean}     root0.locked       the feature is not unlocked
 * @param {string|null} [root0.reason]     `useGate`'s reason, for the CTA label
 * @param {string|null} [root0.capability] `useGate`'s capability, for the add-on the CTA names
 * @param {string}      root0.title        feature name shown in the overlay
 * @param {string}      root0.description  one line on what the feature does
 * @param {string}      [root0.className]
 * @param {Node}        root0.children     the card row
 */
export const PremiumLockSection = ( {
	locked,
	reason,
	capability = null,
	title,
	description,
	className,
	children,
} ) => (
	<div
		className={ classNames(
			styles.section,
			locked && styles.locked,
			className
		) }
	>
		{ /* React 18 has no boolean `inert`; an empty string sets the attribute
		     and `undefined` leaves it off. */ }
		<div className={ styles.content } inert={ locked ? '' : undefined }>
			{ children }
		</div>
		{ locked && (
			<div className={ styles.overlay }>
				<div className={ styles.text }>
					<span className={ styles.title }>{ title }</span>
					<span className={ styles.description }>
						{ description }
					</span>
				</div>
				<UpgradePremiumButton
					reason={ reason }
					capability={ capability }
				/>
			</div>
		) }
	</div>
);
