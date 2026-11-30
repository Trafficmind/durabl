import classNames from 'classnames';
import { CreditCardIcon } from 'assets/icons';
import mastercard from 'assets/brand/cards/Mastercard.svg';
import maestro from 'assets/brand/cards/Maestro.svg';
import visa from 'assets/brand/cards/Visa.svg';
import { FieldBubble } from 'components/FieldBubble';
import { __ } from 'lib/i18n';
import { CardField } from 'hooks/useCardFields';
import styles from './styles.module.css';

// What a field shows while Stripe's frames are not loaded (`locked`).
const PLACEHOLDER = {
	[ CardField.NUMBER ]: '1234 1234 1234 1234',
	[ CardField.EXPIRY ]: __( 'MM / YY' ),
	[ CardField.CVC ]: __( 'CVC' ),
};

/**
 * Card details (Figma 13251:128655): "Card number" with the card brands beside
 * it, then the number — behind a card glyph — the expiry and the security code
 * in one row. Each field is Stripe's frame (`useCardFields`); the frame around
 * it is the page's own, accent while focused and critical while Stripe refuses
 * its value, the reason in a bubble beside it (Figma 12224:120195) — one at a
 * time, so a bubble never hides under the next field.
 *
 * @param {Object}  props
 * @param {Object}  [props.fields]   `useCardFields`' answer
 * @param {boolean} [props.locked]   Stripe not loaded (before the buyer signed
 *                                   up): empty fields stand in
 * @param {string}  [props.idPrefix] makes the error bubbles' ids unique
 */
export const CardFields = ( {
	fields,
	locked = false,
	idPrefix = 'durabl-card',
} ) => {
	const errors = locked ? {} : fields?.errors ?? {};
	// One bubble at a time, beside its field and over the next one: the field
	// being edited, else the first refused one. Every refused field keeps its
	// critical frame.
	const told =
		( errors[ fields?.focused ] && fields.focused ) ||
		Object.values( CardField ).find( ( field ) => errors[ field ] ) ||
		'';

	const box = ( field ) => {
		const error = errors[ field ];
		const errorId = `${ idPrefix }-${ field }-error`;
		return (
			<div
				className={ classNames(
					styles.cell,
					styles[ field ],
					told === field && styles.told
				) }
			>
				<div
					className={ classNames(
						styles.box,
						! locked && fields?.focused === field && styles.focused,
						error && styles.invalid
					) }
				>
					{ CardField.NUMBER === field && (
						<CreditCardIcon
							size={ 20 }
							className={ styles.glyph }
							aria-hidden="true"
						/>
					) }
					{ locked ? (
						<span className={ styles.placeholder }>
							{ PLACEHOLDER[ field ] }
						</span>
					) : (
						<div
							ref={ fields?.refs[ field ] }
							className={ styles.frame }
						/>
					) }
				</div>
				{ told === field && (
					<FieldBubble id={ errorId } stackNarrow>
						{ error }
					</FieldBubble>
				) }
			</div>
		);
	};

	return (
		<div className={ styles.card } aria-hidden={ locked || undefined }>
			<div className={ styles.head }>
				<span className={ styles.label }>{ __( 'Card number' ) }</span>
				<span className={ styles.brands } aria-hidden="true">
					<img src={ mastercard } alt="" width="20" height="12" />
					<img src={ maestro } alt="" width="20" height="12" />
					<img src={ visa } alt="" width="24" height="8" />
				</span>
			</div>
			<div className={ styles.row }>
				{ box( CardField.NUMBER ) }
				{ box( CardField.EXPIRY ) }
				{ box( CardField.CVC ) }
			</div>
		</div>
	);
};
