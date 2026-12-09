import { __ } from 'lib/i18n';
import { CheckIcon, DurablIcon, ShieldCheckIcon } from 'assets/icons';
import { UpgradePremiumButton } from 'components/UpgradePremiumButton';
import {
	useHeldByAnotherAccount,
	useReconnectRequired,
} from 'hooks/useLicense';
import styles from './styles.module.css';

// While the panel rejects the token the plan may be paid already: the card says
// why the page is locked instead of selling it (Settings' activation banner's
// sentence), and no money-back line goes with a reconnect.
const RECONNECT_SUBTITLE = __(
	"Trafficmind rejected this installation's connection token. Reconnect the account to restore cloud features."
);
// Another account's key: that account changes the plan, so nothing is sold.
const ELSEWHERE_SUBTITLE = __(
	'This site’s plan belongs to another Trafficmind account. Change it from that account.'
);

// The subtitle and whether the money-back line goes with it, by the state the
// card is shown in; the texts are translated above and only chosen here.
const leadFor = ( { reconnect, elsewhere, subtitle } ) => {
	if ( reconnect ) {
		return RECONNECT_SUBTITLE;
	}
	return elsewhere ? ELSEWHERE_SUBTITLE : subtitle;
};

/**
 * Premium upsell card shown over a gated page's content: the Durabl mark in
 * two rings, title/subtitle, a feature checklist, the Upgrade CTA and a
 * money-back line. While the panel rejects the token (`useReconnectRequired()`)
 * the subtitle says so and the button reconnects, with no money-back line; while
 * the plan is another account's (`useHeldByAnotherAccount()`) the subtitle says
 * that account changes it, with no button and no money-back line.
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
} ) => {
	const reconnect = useReconnectRequired();
	const elsewhere = useHeldByAnotherAccount();
	const lead = leadFor( { reconnect, elsewhere, subtitle } );
	const promise = reconnect || elsewhere ? null : guarantee;

	return (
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
						{ lead && (
							<p className={ styles.subtitle }>{ lead }</p>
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
					{ promise && (
						<div className={ styles.guarantee }>
							<ShieldCheckIcon
								size={ 18 }
								strokeWidth={ 1.3 }
								className={ styles.guaranteeIcon }
							/>
							<span>{ promise }</span>
						</div>
					) }
				</div>
			</div>
		</div>
	);
};
