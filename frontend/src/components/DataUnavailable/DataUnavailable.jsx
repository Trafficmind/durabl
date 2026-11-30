import { CloudOffIcon } from 'assets/icons';
import { __ } from 'lib/i18n';
import styles from './styles.module.css';

/**
 * The "this could not be fetched" state, shared by every empty surface.
 *
 * One definition because there are three hosts — `NoData` (tables, donuts,
 * plain cards), `ChartPlaceholder`'s `PlaceholderMessage` (all three chart
 * variants) and `MapChart`, whose state sits inside the map and so cannot use
 * either of the others. Each had its own copy of the glyph, the sentence and
 * the 4px pairing, which is three places for the same string to drift.
 *
 * **It deliberately sets no colour.** The host owns that: `NoData` prints it in
 * `--tmc-color-text-secondary`, and its `light` variant inverts to white on the blue
 * Visitors Online card — a colour here would break that inversion. Same reason
 * the glyph is `currentColor`.
 *
 * It sets no positioning either: every host already centres its own box, and
 * the state must not change that box's size — a card cannot resize because its
 * read failed.
 *
 * @param {Object} root0
 * @param {number} [root0.size] glyph size; 18 inline, 24 on the larger map and
 *                              chart surfaces.
 * @param {string} [root0.text] the card's own sentence, already translated; the
 *                              shared one when absent.
 */
export const DataUnavailable = ( { size = 18, text } ) => (
	<span className={ styles.state }>
		<CloudOffIcon size={ size } aria-hidden="true" />
		{ text || __( 'The requested site data is currently unavailable' ) }
	</span>
);
