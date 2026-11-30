import { summaryView } from './summaryRows';

/**
 * The Summary card's rows and its empty-block verdict (`summaryView()`).
 *
 * @param {Object} props SummarySection's props.
 * @return {{cards: Array<Array<Object>>, showsEmpty: boolean, emptyLabel: ?string}} What the card draws.
 */
export const useSummarySection = ( props ) => summaryView( props );
