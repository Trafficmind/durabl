import classNames from 'classnames';
import { forwardRef } from '@wordpress/element';
import { InfoTooltip } from 'components/InfoTooltip';
import { Select } from 'components/Select';
import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

/**
 * Shared "info icon + title + dropdown" card (Figma 111:6523) — used by WAF
 * Status, Security Level, and Anomaly Threshold, which only differ in their
 * title, tooltip, and options.
 *
 * @param {Object}   props
 * @param {string}   props.title
 * @param {string}   props.tooltip       hover/focus tooltip body for the info icon
 * @param {Array}    props.options       `[{ value, label }]`
 * @param {*}        props.value
 * @param {Function} props.onChange
 * @param {boolean}  [props.disabled]
 * @param {string}   [props.placeholder] shown when `value` is unset (e.g. failed/loading)
 * @param {string}   [props.basis]       the card's flex basis in a flex row
 * @param {string}   [props.id]          anchor a link can land on (`hooks/useScrollToHash`)
 * @param {boolean}  [props.landed]      a link just landed on this card — highlight it
 * @param {Object}   ref                 forwarded to the card's root
 */
export const OWASPSettingCard = forwardRef( function OWASPSettingCard(
	{
		title,
		tooltip,
		options,
		value,
		onChange,
		disabled,
		placeholder,
		basis,
		id,
		landed = false,
	},
	ref
) {
	return (
		<PageCard
			ref={ ref }
			id={ id }
			className={ classNames(
				styles.landingTarget,
				landed && styles.landed
			) }
			contentClassName={ styles.card }
			basis={ basis }
		>
			<div className={ styles.header }>
				<InfoTooltip tooltip={ tooltip } iconSize={ 20 } />
				<span className={ styles.title }>{ title }</span>
			</div>
			<Select
				className={ styles.select }
				options={ options }
				value={ value }
				placeholder={ placeholder }
				onChange={ onChange }
				disabled={ disabled }
			/>
		</PageCard>
	);
} );
