import { __ } from 'lib/i18n';
import { CheckIcon, DurablIcon, ShieldCheckIcon } from 'assets/icons';
import { UpgradePremiumButton } from 'components/UpgradePremiumButton';
import styles from './styles.module.css';

/**
 * Premium upsell card shown over a gated page's content: the Durabl mark in
 * two rings, title/subtitle, a feature checklist, the Upgrade CTA and a
 * money-back line.
 * Rendered as an absolute overlay whose gradient fades the (disabled) content
 * behind it — the caller marks the content container `position: relative`.
 *
 * @param {Object}   root0
 * @param {string}   root0.title
 * @param {string}   [root0.subtitle]
 * @param {string[]} [root0.features]   checklist rows.
 * @param {string}   root0.reason       gate reason driving the Upgrade button.
 * @param {string}   [root0.capability] gate capability, for the add-on the button names.
 * @param {string}   [root0.guarantee]  money-back line under the button; the
 *                                      Terms of Service's 30 days by default.
 */
export const PremiumUpsellModal = ( {
	title,
	subtitle,
	features = [],
	reason,
	capability = null,
	guarantee = __( '30-day money-back guarantee' ),
} ) => (
	<div className={ styles.overlay }>
		<div className={ styles.modal }>
			<div className={ styles.header }>
				<div className={ styles.badge }>
					<div className={ styles.badgeInner }>
						<DurablIcon size={ 39 } className={ styles.mark } />
					</div>
				</div>
				<div className={ styles.heading }>
					<h3 className={ styles.title }>{ title }</h3>
					{ subtitle && (
						<p className={ styles.subtitle }>{ subtitle }</p>
					) }
				</div>
			</div>

			{ features.length > 0 && (
				<ul className={ styles.features }>
					{ features.map( ( feature ) => (
						<li key={ feature } className={ styles.feature }>
							<CheckIcon
								width={ 20 }
								height={ 20 }
								strokeWidth={ 1.3 }
								className={ styles.check }
							/>
							<span>{ feature }</span>
						</li>
					) ) }
				</ul>
			) }

			<div className={ styles.footer }>
				<div className={ styles.cta }>
					<UpgradePremiumButton
						reason={ reason }
						capability={ capability }
					/>
				</div>
				{ guarantee && (
					<div className={ styles.guarantee }>
						<ShieldCheckIcon
							size={ 18 }
							strokeWidth={ 1.3 }
							className={ styles.guaranteeIcon }
						/>
						<span>{ guarantee }</span>
					</div>
				) }
			</div>
		</div>
	</div>
);
