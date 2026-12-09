import classNames from 'classnames';

import { __ } from 'lib/i18n';

import { UpgradePremiumButton } from 'components/UpgradePremiumButton';
import {
	useHeldByAnotherAccount,
	useReconnectRequired,
} from 'hooks/useLicense';
import { inert } from 'lib/inert';

import styles from './styles.module.css';

// Another account's key: the overlay says that account changes the plan, in
// place of the feature's pitch, and offers no purchase.
const ELSEWHERE_TEXT = __(
	'This site’s plan belongs to another Trafficmind account. Change it from that account.'
);
// A rejected token: the button reconnects, so the line says why, as the upsell
// card's subtitle does (the activation banner's sentence). It wins over the
// partner key, as everywhere else.
const RECONNECT_TEXT = __(
	"Trafficmind rejected this installation's connection token. Reconnect the account to restore cloud features."
);

const leadFor = ( { reconnect, elsewhere, description } ) => {
	if ( reconnect ) {
		return RECONNECT_TEXT;
	}
	return elsewhere ? ELSEWHERE_TEXT : description;
};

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
} ) => {
	const elsewhere = useHeldByAnotherAccount();
	const reconnect = useReconnectRequired();

	return (
		<div
			className={ classNames(
				styles.section,
				locked && styles.locked,
				className
			) }
		>
			{ /* `inert` takes a string on React 18 and a boolean on 19 (lib/inert). */ }
			<div className={ styles.content } inert={ inert( locked ) }>
				{ children }
			</div>
			{ locked && (
				<div className={ styles.overlay }>
					<div className={ styles.text }>
						<span className={ styles.title }>{ title }</span>
						<span className={ styles.description }>
							{ leadFor( { reconnect, elsewhere, description } ) }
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
};
