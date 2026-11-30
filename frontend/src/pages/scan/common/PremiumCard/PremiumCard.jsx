import classNames from 'classnames';

import { UpgradePremiumButton } from 'components/UpgradePremiumButton';
import { PageCard } from 'components/PageCard';
import { PremiumBadge } from 'components/PremiumBadge';

import styles from '../../scan.module.css';

/**
 * Shell for the Scan summary cards: the card box + the "title + Premium
 * badge" header. Malware Scan and, through `ReputationCard`, Domain Status
 * and Server IP Reputation run on every plan and draw it unlocked. The body
 * and footer are passed as children; the shell height/variant comes via
 * `className`.
 *
 * When the card is locked (`isPremium` false) the real content stays
 * rendered but sits behind a frosted overlay (Figma 167:10763) surfacing the
 * title, description and an upgrade CTA naming the add-on that grants
 * `capability` (generic without the panel's catalog) — the whole overlay only
 * fades in on hover of the card, so the card reads as a plain (unblurred)
 * card at rest and the lock only reveals on interaction. The caller decides
 * whether the card is locked and passes the capability that gates it.
 *
 * @param {Object}  root0
 * @param {string}  root0.title
 * @param {string}  [root0.subtitle]    line under the title.
 * @param {string}  [root0.description] shown in the locked overlay.
 * @param {string}  [root0.className]   shell class (e.g. height variant)
 * @param {boolean} [root0.isPremium]   hide the badge/overlay when unlocked
 * @param {string}  [root0.capability]  the `FeatureKeys` value that gates the
 *                                      card; names the add-on in the CTA
 * @param {Node}    [root0.status]      header slot shown once subscribed (the
 *                                      card's own verdict pill)
 * @param {boolean} [root0.divided]     line under the title (default on)
 * @param           root0.children
 * @param {Object}  root0.pageCardProps header class hooks passed to `PageCard`.
 */
export const PremiumCard = ( {
	title,
	subtitle,
	description,
	className,
	isPremium,
	capability = null,
	status,
	divided = true,
	children,
	...pageCardProps
} ) => (
	<PageCard
		className={ classNames( styles.premiumCard, className ) }
		title={ title }
		subtitle={ subtitle }
		divided={ divided }
		actions={ isPremium ? status : <PremiumBadge /> }
		contentClassName={ styles.premiumCardContent }
		titleClassName={ styles.cardTitle }
		{ ...pageCardProps }
	>
		{ children }
		{ ! isPremium && (
			<div className={ styles.lockOverlay }>
				<div className={ styles.lockText }>
					<span className={ styles.lockTitle }>{ title }</span>
					{ description && (
						<span className={ styles.lockDesc }>
							{ description }
						</span>
					) }
				</div>
				<UpgradePremiumButton
					reason="needsSubscription"
					capability={ capability }
				/>
			</div>
		) }
	</PageCard>
);
