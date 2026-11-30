import { __ } from 'lib/i18n';

import { Button } from 'components/Button';
import { PlayIcon, CalendarDaysIcon } from 'assets/icons';

import styles from '../../../scan.module.css';

// While a scan runs the button is busy, whatever it would say otherwise.
const RUNNING_LABEL = __( 'Loading' );

/**
 * Start Scan and when the last scan ran, the date at the far end: the Scan type
 * card's action row. Start/stop failures go to the shared mutation error toast.
 *
 * @param {Object}   props
 * @param {boolean}  props.scanRunning
 * @param {boolean}  props.loading
 * @param {string}   props.buttonLabel  what the idle button says
 * @param {?string}  props.lastRunLabel
 * @param {Function} props.onStart
 */
export const ScanStartAction = ( {
	scanRunning,
	loading,
	buttonLabel,
	lastRunLabel,
	onStart,
} ) => (
	<div className={ styles.scanTypeActionsRow }>
		{ /* The button set's s accent main (Figma 11714:152413): the shared
		     Button's default size, so no page rule restyles it. */ }
		<Button
			icon={ <PlayIcon size={ 16 } /> }
			loading={ scanRunning }
			onClick={ onStart }
			disabled={ loading }
		>
			{ scanRunning ? RUNNING_LABEL : buttonLabel }
		</Button>
		{ lastRunLabel && (
			<div className={ styles.scanTypeLastRun }>
				<CalendarDaysIcon size={ 18 } />
				<span>{ lastRunLabel }</span>
			</div>
		) }
	</div>
);
