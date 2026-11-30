import classNames from 'classnames';
import { Clock4Icon, CreditCardIcon } from 'assets/icons';
import paypalPay from 'assets/brand/payments/PayPalPay.svg';
import paypalPal from 'assets/brand/payments/PayPalPal.svg';
import klarna from 'assets/brand/payments/Klarna.svg';
import { CardFields } from 'components/CardFields';
import { Note } from 'components/Note';
import { __ } from 'lib/i18n';
import { PayMethod, WALLETS } from '../../paymentMethods';
import styles from './styles.module.css';

// A notice's glyph where the design draws its own (Figma 12226:392582): the
// clock on its 18px grid.
const NOTICE_ICONS = {
	clock: { icon: Clock4Icon, strokeWidth: 1.17 },
};

// Each method's name, for its button; translated one by one.
const METHOD_NAME = {
	[ PayMethod.CARD ]: __( 'Card' ),
	[ PayMethod.PAYPAL ]: __( 'PayPal' ),
	[ PayMethod.KLARNA ]: __( 'Klarna' ),
};

// What happens after "Complete purchase" with a method that leaves the page.
const AWAY_HINT = {
	[ PayMethod.PAYPAL ]: __(
		'After Complete purchase you approve the payment with PayPal and come back here'
	),
	[ PayMethod.KLARNA ]: __(
		'After Complete purchase you approve the payment with Klarna and come back here'
	),
};

// A method's face in its button (Figma 13251:128649): the card glyph and its
// name, PayPal's two-part wordmark in its 54px box, Klarna's wordmark.
const MethodFace = ( { method } ) => {
	if ( PayMethod.PAYPAL === method ) {
		return (
			<span className={ styles.paypal } aria-hidden="true">
				<img src={ paypalPay } alt="" className={ styles.paypalPay } />
				<img src={ paypalPal } alt="" className={ styles.paypalPal } />
			</span>
		);
	}
	if ( PayMethod.KLARNA === method ) {
		return (
			<img
				src={ klarna }
				alt=""
				width="54"
				height="13"
				aria-hidden="true"
			/>
		);
	}
	return (
		<>
			<CreditCardIcon size={ 20 } aria-hidden="true" />
			<span aria-hidden="true">{ METHOD_NAME[ PayMethod.CARD ] }</span>
		</>
	);
};

// A wallet's cell: in the row's frame, which hides the button's own outline;
// out of sight until Stripe shows it.
const walletClass = ( express, wallet ) => {
	if ( ! express.shown.includes( wallet ) ) {
		return classNames( styles.wallet, styles.walletHidden );
	}
	return classNames(
		styles.wallet,
		styles.walletFramed,
		'applePay' === wallet && styles.walletTinted
	);
};

/**
 * Payment details (Plans design, Figma 13251:128646): the method row — a card,
 * PayPal or Klarna — the notice of a refused purchase (Figma 12224:120195),
 * then the card number, expiry and security code as Stripe's separate fields
 * (`components/CardFields`), so card data stays in Stripe's frames. PayPal and
 * Klarna show a line instead: the buyer approves the payment on their page.
 *
 * @param {Object}   props
 * @param {Object}   props.cardFields `useCardFields`' answer
 * @param {Object}   [props.express]  Stripe's Apple Pay / Google Pay buttons:
 *                                    `{ refs, shown, count }`
 * @param {string[]} props.methods    the row's methods; none hides the row
 * @param {string}   props.method     the chosen `PayMethod`
 * @param {Function} props.onMethod   picks a method
 * @param {boolean}  props.loading    while Stripe.js loads
 * @param {?string}  props.error      why the fields could not load
 * @param {?Object}  props.notice     `{ tone, icon?, title, description }`: a
 *                                    refused purchase
 * @param {boolean}  [props.locked]   before the buyer signed up: Stripe is not
 *                                    loaded, empty fields stand in
 */
export const PaymentMethod = ( {
	cardFields,
	express,
	methods = [],
	method = PayMethod.CARD,
	onMethod,
	loading,
	error,
	notice,
	locked = false,
} ) => (
	<div className={ styles.field }>
		{ methods.length > 1 && (
			<div className={ styles.methods }>
				<span className={ styles.label }>
					{ __( 'Payment method' ) }
				</span>
				{ /* One row, as the design's (Figma 13251:128649): Card, PayPal,
				     Stripe's Apple Pay and Google Pay buttons — a cell each — then
				     Klarna. A wallet is laid out out of sight until Stripe shows
				     it: the row grows then. */ }
				<div
					className={ styles.options }
					style={ {
						'--method-columns':
							methods.length + ( express?.count ?? 0 ),
					} }
				>
					{ methods.flatMap( ( kind ) => [
						<button
							key={ kind }
							type="button"
							className={ classNames(
								styles.option,
								kind === method && styles.chosen
							) }
							aria-pressed={ kind === method }
							aria-label={ METHOD_NAME[ kind ] }
							onClick={ () => onMethod?.( kind ) }
						>
							<MethodFace method={ kind } />
						</button>,
						...( PayMethod.PAYPAL === kind && express
							? WALLETS.map( ( wallet ) => (
									<div
										key={ wallet }
										className={ walletClass(
											express,
											wallet
										) }
									>
										<div ref={ express.refs[ wallet ] } />
									</div>
							  ) )
							: [] ),
					] ) }
				</div>
			</div>
		) }
		{ notice && (
			<Note
				tone={ notice.tone }
				icon={ NOTICE_ICONS[ notice.icon ]?.icon }
				iconStrokeWidth={ NOTICE_ICONS[ notice.icon ]?.strokeWidth }
				description={ notice.description }
				fill
			>
				{ notice.title }
			</Note>
		) }
		{ loading && (
			<p className={ styles.note }>
				{ __( 'Loading the payment form…' ) }
			</p>
		) }
		{ error && (
			<p className={ styles.error } role="alert">
				{ error }
			</p>
		) }
		{ PayMethod.CARD === method ? (
			<CardFields
				fields={ cardFields }
				locked={ locked }
				idPrefix="durabl-checkout-card"
			/>
		) : (
			<p className={ styles.note }>{ AWAY_HINT[ method ] }</p>
		) }
	</div>
);
