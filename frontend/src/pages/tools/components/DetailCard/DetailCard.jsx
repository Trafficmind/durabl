import { isValidElement } from '@wordpress/element';
import classNames from 'classnames';
import { TruncatedLabel } from 'components/TruncatedLabel';
import s from './styles.module.css';

// The titled cards of an open Live Traffic request and an open Audit Log
// record, and their label/value rows.

/**
 * A value as a card prints it: an empty one as a dash (the design's "–"), an
 * element (a badge) as it is, anything else as text.
 *
 * @param {*} value
 * @return {*} what to render
 */
export const shown = ( value ) => {
	if ( value === '' || value === null || value === undefined ) {
		return '–';
	}
	return isValidElement( value ) ? value : String( value );
};

/**
 * A label over its value.
 *
 * @param {Object} props
 * @param {string} props.label
 * @param {*}      props.value text, a number or an element; empty prints "–"
 */
export const DetailField = ( { label, value } ) => (
	<div className={ s.field }>
		<span className={ s.label }>{ label }</span>
		<span className={ s.value }>{ shown( value ) }</span>
	</div>
);

/**
 * Two fields on one row. By default the second sits against the card's right
 * edge (Live Traffic); with `columns` the first takes a 100px column and the
 * second follows it (Audit Log).
 *
 * @param {Object}          props
 * @param {Array<Array<*>>} props.fields    two `[ label, value ]` pairs
 * @param {boolean}         [props.columns] the 100px-column layout
 */
export const DetailFieldPair = ( { fields, columns = false } ) =>
	columns ? (
		<div className={ s.fieldColumns }>
			{ fields.map( ( [ label, value ] ) => (
				<DetailField key={ label } label={ label } value={ value } />
			) ) }
		</div>
	) : (
		<div className={ s.fieldPair }>
			{ fields.map( ( [ label, value ], index ) => (
				<span
					key={ label }
					className={ classNames(
						s.pairItem,
						index > 0 && s.pairItemEnd
					) }
				>
					<span className={ s.label }>{ label }</span>
					<span className={ s.value }>{ shown( value ) }</span>
				</span>
			) ) }
		</div>
	);

/**
 * A titled card whose children are rows, each ruled off from the next.
 *
 * @param {Object}  props
 * @param {string}  props.title
 * @param {boolean} [props.wide]   spans the whole panel instead of one column
 * @param {*}       props.children
 */
export const DetailCard = ( { title, wide = false, children } ) => (
	<section className={ classNames( s.card, wide && s.cardWide ) }>
		<TruncatedLabel bare as="h4" className={ s.cardTitle } text={ title } />
		<div className={ s.fields }>{ children }</div>
	</section>
);
