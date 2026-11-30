import { __ } from 'lib/i18n';
import { Drawer } from 'components/Drawer';
import CompareRuns from './CompareRuns';
import RunHistory from './RunHistory';
import { useRunHistoryDrawer } from '../hooks/useRunHistoryDrawer';

/**
 * A URL's drawer (Figma 12776:223519 → 12712:149497): its run history, and
 * from there the comparison of two of its runs, with an arrow back. One panel
 * for both views, so the switch between them does not slide a second drawer
 * in.
 *
 * @param {Object}   props
 * @param {Object}   props.drawer   `useHistoryView()`'s drawer: the URL, the
 *                                  view and the history's filters
 * @param {Function} props.onUpdate merges into the drawer's state
 * @param {Function} props.onSelect opens a run's details, by id
 * @param {Function} props.onClose  closes the drawer; the focus goes back to
 *                                  the URL's History button first
 */
export default function RunHistoryDrawer( {
	drawer,
	onUpdate,
	onSelect,
	onClose,
} ) {
	const { heading, close } = useRunHistoryDrawer( drawer.url, onClose );
	// Both translated up front, then chosen by the view.
	const labels = {
		history: __( 'Run history' ),
		compare: __( 'Compare runs' ),
	};

	return (
		<Drawer
			open
			onClose={ close }
			label={ labels[ drawer.view ] }
			spacious
			widthRatio={ 0.57 }
			maxWidth={ 680 }
		>
			{ 'compare' === drawer.view ? (
				<CompareRuns
					url={ drawer.url }
					headingRef={ heading }
					onBack={ () => onUpdate( { view: 'history' } ) }
					onClose={ close }
				/>
			) : (
				<RunHistory
					drawer={ drawer }
					headingRef={ heading }
					onUpdate={ onUpdate }
					onSelect={ onSelect }
					onClose={ close }
				/>
			) }
		</Drawer>
	);
}
