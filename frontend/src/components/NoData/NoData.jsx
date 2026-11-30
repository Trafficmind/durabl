import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { DataUnavailable } from 'components/DataUnavailable';
import styles from './styles.module.css';

/**
 * Shared empty-state for charts/cards — one consistent style everywhere.
 *
 * Two states, and the second is not a variant of the first: **empty** ("No data
 * available", or the caller's own wording) says the read succeeded and there was
 * nothing in it, while **unavailable** says nobody managed to read it. The
 * caller's `label` is deliberately *not* kept in the unavailable state — the
 * specific ones are the most misleading of all when the fetch failed ("No
 * requests recorded yet" is a claim about a log nothing could open).
 *
 * @param {Object}        props
 * @param {number|string} [props.height]          optional fixed height; fills the parent otherwise
 * @param {string}        [props.label]           custom message (defaults to "No data available");
 *                                                ignored while unavailable
 * @param {boolean}       [props.light]           white text, for dark/coloured backgrounds
 * @param {boolean}       [props.unavailable]     this block's own read failed. Absent, the
 *                                                block shows its ordinary empty state — a
 *                                                block never reports a neighbour's failure
 * @param {boolean}       [props.isLoading]       this surface's own read is still in flight,
 *                                                which outranks both unavailable inputs
 * @param {string}        [props.unavailableText] the block's own sentence for the
 *                                                unavailable state; the shared one when absent
 */
export const NoData = ( {
	height,
	label,
	light = false,
	unavailable,
	isLoading = false,
	unavailableText,
} ) => {
	// Only this block's own verdict. It used to fall back to a page-wide
	// signal, which made every *empty* block on a page claim a failure that
	// belonged to one of its neighbours. Loading still outranks it: a read in
	// flight has not failed.
	const isUnavailable = ! isLoading && !! unavailable;

	return (
		<div
			className={ classNames( styles.noData, light && styles.light ) }
			style={ height ? { height } : undefined }
		>
			{ isUnavailable ? (
				<DataUnavailable text={ unavailableText } />
			) : (
				label || __( 'No data available' )
			) }
		</div>
	);
};
