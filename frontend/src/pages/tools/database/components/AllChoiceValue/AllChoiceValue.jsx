import { components } from 'react-select';
import { Checkbox } from 'components/Checkbox';
import { ALL } from '../../selection';
import styles from './styles.module.css';

/**
 * The chosen-value part of the tab's "all, or these" fields (Tables to
 * include, Find and replace → Tables and Columns): the "all" choice reads as
 * the field's plain value, "All tables (96)", as the design draws it, rather
 * than as a chip with a remove button; tables or columns picked one by one
 * stay chips.
 *
 * @param {Object} props react-select's `MultiValue` props
 */
const MultiValue = ( props ) =>
	ALL === props.data.value ? (
		<span className={ styles.value }>{ props.data.label }</span>
	) : (
		<components.MultiValue { ...props } />
	);

/**
 * A menu entry with a checkbox showing whether it is chosen. The entry is
 * drawn as unselected so the menu keeps its plain background; the chosen state
 * stays in the checkbox and in `aria-selected`, which react-select puts on the
 * entry from the real state.
 *
 * @param {Object} props react-select's `Option` props
 */
const Option = ( props ) => (
	<components.Option { ...props } isSelected={ false }>
		<span className={ styles.option }>
			<Checkbox
				solid
				checked={ props.isSelected }
				readOnly
				tabIndex={ -1 }
				aria-hidden="true"
				className={ styles.check }
			/>
			<span className={ styles.label }>{ props.children }</span>
		</span>
	</components.Option>
);

/**
 * The props every such field passes to its `MultiSelect`: the chosen values
 * on one line, cut off where the field ends — the menu lists every choice
 * ticked — and the chosen entries kept in the menu with their checkbox.
 */
export const CHOICE_FIELD_PROPS = {
	components: { MultiValue, Option },
	hideSelectedOptions: false,
	styles: {
		valueContainer: { flexWrap: 'nowrap', overflow: 'hidden' },
		multiValue: { flexShrink: 0 },
	},
};
