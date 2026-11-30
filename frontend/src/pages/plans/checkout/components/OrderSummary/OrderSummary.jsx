import classNames from 'classnames';
import { createInterpolateElement } from '@wordpress/element';
import { PageCard } from 'components/PageCard';
import { Button } from 'components/Button';
import { __ } from 'lib/i18n';
import { FEATURE_ICONS } from '../../../lib/featureIcons';
import styles from './styles.module.css';

const PREMIUM_BUNDLE = __( 'Premium bundle' );
const SUBTOTAL = __( 'Subtotal' );
const UNUSED_TIME = __( 'Unused time' );

// "Processing…" by the button's spinner while the purchase runs (Figma
// 12224:119778).
const BUSY_LABEL = __( 'Processing…' );

/**
 * Order summary (Plans design, Figma 13258:129102): the plan in a tinted box —
 * its name, its price and the interval — and its features; under a rule the
 * price rows, the total due today, "Complete purchase" and the renewal terms.
 * A single plan with no discount is one "Subtotal" row; an order of several
 * plans lists them, then the bundle discount in green. A refused purchase is
 * said over the payment form (`PaymentMethod`'s notice); what keeps the order
 * from being priced or bought, over the button.
 *
 * @param {Object}   props
 * @param {Object}   props.plan         `{ name, price, per }`: the box, price formatted
 * @param {Array}    props.features     `{ icon, text }[]`, `PLAN_COPY`'s
 * @param {Array}    props.lines        `{ key, name, amount }[]`, amounts formatted
 * @param {?string}  props.discount     the bundle discount, formatted, or null
 * @param {string}   props.discountName the discount's name in the panel
 * @param {string}   props.vatLabel     "VAT (Switzerland, 8.1%)"
 * @param {?string}  props.lineName     a change's name for its one plan row ("Premium · yearly"), or null for "Subtotal"
 * @param {?string}  props.unused       a change's credit for unused time, formatted, or null
 * @param {?string}  props.unusedLabel  that row's label ("Credit for unused CDN plan time"), or null
 * @param {?string}  props.vat          formatted; null leaves the row out
 * @param {?string}  props.credit       the account credit it takes, formatted, or null
 * @param {?string}  props.creditNote   what it leaves as account credit, or null
 * @param {string}   props.total        formatted
 * @param {?string}  props.note         a line under the total (a trial, the seats)
 * @param {string}   props.renewal      the renewal sentence
 * @param {?string}  props.termsUrl
 * @param {?string}  props.privacyUrl
 * @param {string}   props.action       the button's label: "Complete purchase", or "Change plan" for a change
 * @param {boolean}  props.canPurchase
 * @param {boolean}  props.busy
 * @param {?string}  props.error        why the order cannot be priced or bought
 * @param {Function} props.onPurchase
 */
export const OrderSummary = ( {
	plan,
	features,
	lines,
	discount,
	discountName,
	vatLabel,
	vat,
	lineName,
	unused,
	unusedLabel,
	credit,
	creditNote,
	total,
	note,
	renewal,
	termsUrl,
	privacyUrl,
	action,
	canPurchase,
	busy,
	error,
	onPurchase,
} ) => {
	const subtotalOnly = 1 === lines.length && ! discount;

	return (
		<PageCard padding="none" rounded contentClassName={ styles.card }>
			<div className={ styles.plan }>
				<div className={ styles.box }>
					<h2 className={ styles.name }>{ plan.name }</h2>
					<p className={ styles.price }>
						<span className={ styles.amount }>{ plan.price }</span>
						<span className={ styles.per }>{ plan.per }</span>
					</p>
				</div>
				{ features.length > 0 && (
					<ul className={ styles.features }>
						{ features.map( ( feature ) => {
							const Icon = FEATURE_ICONS[ feature.icon ];
							return (
								<li key={ feature.text }>
									{ Icon && (
										<Icon size={ 20 } aria-hidden="true" />
									) }
									{ feature.text }
								</li>
							);
						} ) }
					</ul>
				) }
			</div>

			<div className={ styles.details }>
				<div className={ styles.lines }>
					{ subtotalOnly ? (
						<div className={ styles.line }>
							<span>{ lineName || SUBTOTAL }</span>
							<span>{ lines[ 0 ].amount }</span>
						</div>
					) : (
						lines.map( ( line ) => (
							<div key={ line.key } className={ styles.line }>
								<span>{ line.name }</span>
								<span>{ line.amount }</span>
							</div>
						) )
					) }
					{ discount && (
						<div
							className={ classNames(
								styles.line,
								styles.discount
							) }
						>
							<span>{ discountName || PREMIUM_BUNDLE }</span>
							<span>{ discount }</span>
						</div>
					) }
					{ /* The credit for unused time: its amount alone in green
					     (Figma 13306:128596). */ }
					{ unused && (
						<div className={ styles.line }>
							<span>{ unusedLabel || UNUSED_TIME }</span>
							<span className={ styles.discount }>
								{ unused }
							</span>
						</div>
					) }
					{ null !== vat && (
						<div className={ styles.line }>
							<span>{ vatLabel }</span>
							<span>{ vat }</span>
						</div>
					) }
					{ credit && (
						<div
							className={ classNames(
								styles.line,
								styles.discount
							) }
						>
							<span>{ __( 'Account credit' ) }</span>
							<span>{ credit }</span>
						</div>
					) }
					<div className={ classNames( styles.line, styles.total ) }>
						<span>{ __( 'Total due today' ) }</span>
						<span>{ total }</span>
					</div>
					{ note && <p className={ styles.note }>{ note }</p> }
					{ creditNote && (
						<p className={ styles.note }>{ creditNote }</p>
					) }
				</div>
				<div className={ styles.foot }>
					{ error && (
						<p className={ styles.error } role="alert">
							{ error }
						</p>
					) }
					{ /* Running, it keeps its accent look: the spinner already
					     holds it still. */ }
					<Button
						size="lg"
						className={ styles.cta }
						disabled={ ! canPurchase && ! busy }
						loading={ busy }
						onClick={ onPurchase }
					>
						{ busy ? BUSY_LABEL : action }
					</Button>
					<p className={ styles.terms }>
						{ renewal }{ ' ' }
						{ createInterpolateElement(
							__(
								'By purchasing, you agree to the <terms>Terms of Service</terms> and <privacy>Privacy Policy</privacy>'
							),
							{
								terms: (
									// eslint-disable-next-line jsx-a11y/anchor-has-content -- the text is interpolated.
									<a
										href={ termsUrl }
										target="_blank"
										rel="noopener noreferrer"
									/>
								),
								privacy: (
									// eslint-disable-next-line jsx-a11y/anchor-has-content -- the text is interpolated.
									<a
										href={ privacyUrl }
										target="_blank"
										rel="noopener noreferrer"
									/>
								),
							}
						) }
					</p>
				</div>
			</div>
		</PageCard>
	);
};
