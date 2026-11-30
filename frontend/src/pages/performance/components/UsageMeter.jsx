import { createInterpolateElement } from '@wordpress/element';
import { InfoTooltip } from 'components/InfoTooltip';
import { __, _n, sprintf, formatDate } from 'lib/i18n';
import styles from '../performance.module.css';

/**
 * The monthly test allowance at the end of the run-test row (Figma
 * 12600:174436): the used count in Medium, the rest muted, and the reset date
 * in the info icon's tooltip.
 *
 * @param {Object}  props
 * @param {Object}  [props.usage]   `/performance/usage`: `used`, `limit`, `resets_at`
 * @param {boolean} [props.loading]
 * @param {*}       [props.error]
 */
export default function UsageMeter( { usage, loading, error } ) {
	if ( loading ) {
		return (
			<span role="status" className={ styles.limit }>
				{ __( 'Loading monthly usage…' ) }
			</span>
		);
	}
	if ( error ) {
		return (
			<span role="status" className={ styles.limit }>
				{ __( 'Monthly usage is unavailable' ) }
			</span>
		);
	}
	if ( ! usage ) {
		return null;
	}
	const resets = sprintf(
		/* translators: %s: the date the monthly test allowance resets (the quota month is UTC). */
		__( 'Resets %s (UTC)' ),
		// The quota month is the UTC calendar month and resets at 00:00 UTC
		// on the 1st, so the date is printed in UTC: in local time a browser
		// west of UTC would name the last day of the previous month.
		formatDate( usage.resets_at, {
			timeZone: 'UTC',
			dateStyle: 'medium',
		} )
	);
	return (
		<span className={ `${ styles.limit } ${ styles.limitInfo }` }>
			<span role="status">
				{ createInterpolateElement(
					sprintf(
						/* translators: 1: used tests, 2: monthly limit. Keep the <used> tags around the first number. */
						_n(
							'<used>%1$s</used> / %2$s test this month',
							'<used>%1$s</used> / %2$s tests this month',
							usage.limit
						),
						usage.used,
						usage.limit
					),
					{ used: <span className={ styles.limitUsed } /> }
				) }
			</span>
			<InfoTooltip
				tooltip={ resets }
				iconSize={ 20 }
				align="end"
				side="top"
				nowrap
				muted
			/>
		</span>
	);
}
