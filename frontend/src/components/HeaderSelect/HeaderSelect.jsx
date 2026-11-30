import { Select } from 'components/Select';

/**
 * The select in a card header (Figma): at least 146 × 36, widening to its
 * label, its menu opening to the right edge. One component so every card
 * header picks the same size and alignment; any Select prop passes through.
 * `hug` is the newer card header's field (Caching Overview): no minimum
 * width, 10px side padding, a 16px chevron 8px from the label.
 *
 * @param {Object}  props       Select props (options, value, onChange, className…)
 * @param {boolean} [props.hug] size to the label with no minimum width
 */
export const HeaderSelect = ( { hug = false, ...props } ) => (
	<Select fit align="right" compact={ hug } hug={ hug } { ...props } />
);
