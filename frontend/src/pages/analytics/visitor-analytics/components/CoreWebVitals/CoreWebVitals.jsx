import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

// Ordered bar segments: good (green) → needs improvement (orange) → poor (red).
const SEGMENTS = [
	{ key: 'good', className: 'segGood', label: __( 'Good' ) },
	{
		key: 'needsImprovement',
		className: 'segNeeds',
		label: __( 'Needs improvement' ),
	},
	{ key: 'poor', className: 'segPoor', label: __( 'Poor' ) },
];

/**
 * Core Web Vitals KPI card (Figma 71:4423): one row per metric — a fixed-width
 * label and a segmented bar showing the good / needs-improvement / poor split
 * (green / orange / red). Each segment reveals its rating on hover. Sits in the
 * Visitor Analytics KPI row and, like the KpiCards, is clickable.
 *
 * @param {Object}   props
 * @param {Array}    props.items     `{ label, good, needsImprovement, poor }[]` (percentages)
 * @param {Function} [props.onClick] makes the card an interactive button
 * @param {boolean}  [props.active]  highlight as the selected card
 * @param {string}   [props.basis]   basis for the card
 */
export const CoreWebVitals = ( {
	items = [],
	onClick,
	active = false,
	basis,
} ) => {
	const clickable = typeof onClick === 'function';
	const clickProps = clickable
		? {
				role: 'button',
				tabIndex: 0,
				onClick,
				onKeyDown: ( event ) => {
					if ( event.key === 'Enter' || event.key === ' ' ) {
						event.preventDefault();
						onClick();
					}
				},
		  }
		: {};

	return (
		<PageCard
			padding="compact"
			basis={ basis }
			className={ classNames(
				styles.card,
				clickable && styles.clickable,
				active && styles.cardActive
			) }
			{ ...clickProps }
			contentClassName={ styles.content }
		>
			<p className={ styles.title }>{ __( 'Core Web Vitals' ) }</p>
			<div className={ styles.body }>
				{ items.map( ( item ) => (
					<div key={ item.label } className={ styles.row }>
						<span className={ styles.label }>{ item.label }</span>
						<div className={ styles.track }>
							{ SEGMENTS.map( ( seg ) => {
								const value = Number( item[ seg.key ] ?? 0 );
								if ( value <= 0 ) {
									return null;
								}
								return (
									<span
										key={ seg.key }
										className={ classNames(
											styles.seg,
											styles[ seg.className ]
										) }
										style={ { width: `${ value }%` } }
									>
										<span className={ styles.segTip }>
											{ seg.label }
										</span>
									</span>
								);
							} ) }
						</div>
					</div>
				) ) }
			</div>
		</PageCard>
	);
};
