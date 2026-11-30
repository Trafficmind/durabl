import { DataUnavailable } from 'components/DataUnavailable';
import styles from './styles.module.css';

/**
 * Centered empty-state message overlaid on a chart placeholder: a small icon,
 * a headline and an optional supporting line. Shared by the chart placeholders,
 * which is why the unavailable state lives here rather than in each of the
 * three — one swap covers area, column and bar.
 *
 * When this card's own read has failed the card's copy is replaced wholesale.
 * Dropping the description as well as the
 * title is the point: these cards are written to explain what *will* fill them
 * ("Uploads, refreshes and deletions will appear after files synchronize"), which
 * is exactly the wrong promise to make about a fetch that failed. The skeleton
 * curve behind it stays either way — it is what keeps the card the same size.
 *
 * @param {Object}   root0
 * @param {Function} root0.icon              icon component (rendered at 18px).
 * @param {string}   root0.title             headline.
 * @param {string}   [root0.description]     supporting line under the headline.
 * @param {boolean}  [root0.unavailable]     this card's own read failed.
 * @param {string}   [root0.unavailableText] the card's own sentence for the
 *                                           unavailable state; the shared one when absent.
 */
export const PlaceholderMessage = ( {
	icon: Icon,
	title,
	description,
	unavailable,
	unavailableText,
} ) => {
	if ( unavailable ) {
		return (
			<div className={ styles.message }>
				<DataUnavailable text={ unavailableText } />
			</div>
		);
	}

	return (
		<div className={ styles.message }>
			{ Icon && <Icon size={ 18 } /> }
			<span className={ styles.messageTitle }>{ title }</span>
			{ description && (
				<span className={ styles.messageText }>{ description }</span>
			) }
		</div>
	);
};
