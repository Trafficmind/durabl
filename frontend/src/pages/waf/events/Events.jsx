import EventsTotals from './components/EventsTotals';
import EventsSummary from './components/EventsSummary';
import { EventsBreakdown } from './components/EventsBreakdown';
import LogSnapshotsTable from './components/LogSnapshotsTable';

/**
 * WAF Events tab. The period is owned by the page header (Waf.jsx) and threaded
 * down to every section.
 * @param {Object} props
 * @param {string} props.period
 */
const Events = ( { period } ) => (
	<>
		<EventsTotals period={ period } />
		<EventsSummary period={ period } />
		<LogSnapshotsTable period={ period } />
		<EventsBreakdown period={ period } />
	</>
);

export default Events;
