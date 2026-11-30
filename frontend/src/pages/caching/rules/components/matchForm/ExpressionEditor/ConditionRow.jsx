import { __ } from 'lib/i18n';
import { Select } from 'components/Select';
import { RowActionsMenu } from 'components/RowActionsMenu';
import {
	ListPlusIcon,
	SquareSplitVerticalIcon,
	Trash2Icon,
} from 'assets/icons';
import {
	EXPRESSION_OPERATOR_LABELS,
	FIELD_OPERATORS,
	RULE_TYPE_OPTIONS,
} from '../../../constants';
import ConditionValueField from './ConditionValueField';
import s from './styles.module.css';

/*
 * One condition of a group (Figma "Create Custom Rule"): dimension, match type
 * and value side by side with no labels, then the ⋮ menu. And adds a condition
 * after this one in its group, Or starts a new group after this one's group,
 * Delete removes the condition.
 */
const ConditionRow = ( {
	cond,
	groupIdx,
	condIdx,
	onFieldChange,
	onOperatorChange,
	onValueChange,
	onAddCondition,
	onAddGroup,
	onRemove,
} ) => {
	const operatorOptions = ( FIELD_OPERATORS[ cond.field ] ?? [] ).map(
		( value ) => ( {
			value,
			label: EXPRESSION_OPERATOR_LABELS[ value ],
		} )
	);

	const menuItems = [
		{
			key: 'and',
			label: __( 'And' ),
			icon: <ListPlusIcon size={ 20 } />,
			onClick: () => onAddCondition( groupIdx, condIdx ),
		},
		{
			key: 'or',
			label: __( 'Or' ),
			icon: <SquareSplitVerticalIcon size={ 20 } />,
			onClick: () => onAddGroup( groupIdx ),
		},
		{
			key: 'delete',
			label: __( 'Delete' ),
			icon: <Trash2Icon size={ 20 } />,
			onClick: () => onRemove( groupIdx, condIdx ),
		},
	];

	return (
		<div className={ s.condition }>
			<Select
				size="lg"
				className={ s.grow }
				options={ RULE_TYPE_OPTIONS }
				value={ cond.field }
				onChange={ ( value ) =>
					onFieldChange( groupIdx, condIdx, value )
				}
				placeholder={ __( 'Select dimension' ) }
				ariaLabel={ __( 'Dimension' ) }
			/>
			<Select
				size="lg"
				className={ s.grow }
				options={ operatorOptions }
				value={ cond.operator }
				onChange={ ( value ) =>
					onOperatorChange( groupIdx, condIdx, value )
				}
				placeholder={ __( 'equals' ) }
				ariaLabel={ __( 'Match type' ) }
				disabled={ ! cond.field }
			/>
			<div className={ s.grow }>
				<ConditionValueField
					field={ cond.field }
					cond={ cond }
					groupIdx={ groupIdx }
					condIdx={ condIdx }
					onChange={ ( newVal ) =>
						onValueChange( groupIdx, condIdx, newVal )
					}
				/>
			</div>
			<div className={ s.menu }>
				<RowActionsMenu
					label={ __( 'Condition actions' ) }
					items={ menuItems }
					hug
					large
					menuClassName={ s.menuList }
				/>
			</div>
		</div>
	);
};

export default ConditionRow;
