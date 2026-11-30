import { useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import {
	buildExpression,
	parseExpression,
	expressionHasUnknownFields,
} from '../../../../common/utils';
import { useConditionGroups } from '../../../../common/hooks/useConditionGroups';
import { useDraftChanged } from '../../../../common/hooks/useDraftChanged';
import { useExpressionEditMode } from '../../../../common/hooks/useExpressionEditMode';
import {
	CUSTOM_RULES_FIELD_OPERATORS,
	CUSTOM_RULE_ACTIONS,
	CUSTOM_WAF_RULE_TYPES,
} from '../../../../constants';
import {
	useCreateCustomRuleMutation,
	useUpdateCustomRuleMutation,
} from '../../../hooks/useCustomRulesApi';

// Fields the builder can model. A rule referencing anything else (e.g. a
// panel-authored rule using hostname/full URI/AS number) is shown read-only.
const KNOWN_FIELDS = Object.values( CUSTOM_WAF_RULE_TYPES );

// An empty expression, said where it is written: the raw editor's text, or
// the builder's conditions — in the words the empty preview already uses.
// Both translated up front, never chosen between two `__()` calls.
const REQUIRED = {
	expression: __( 'Expression is required' ),
	conditions: __( 'Add conditions to build your rule expression' ),
};

export const useEditCustomRule = ( { rule, isCreating, onClose } ) => {
	// A refused Create or Save puts the focus on the first field it marked.
	const { ref: formRef, focusInvalid } = useFocusFirstInvalid();
	const initialParsed = rule?.expression
		? parseExpression( rule.expression )
		: [];

	// A rule using fields the builder can't model is read-only: it is managed
	// on the platform, and the plugin can neither map it into the builder
	// nor re-validate it locally.
	const isReadOnly =
		! isCreating &&
		expressionHasUnknownFields( rule?.expression || '', KNOWN_FIELDS );

	const [ name, setName ] = useState( rule?.name || '' );
	const [ action, setAction ] = useState(
		rule?.action || CUSTOM_RULE_ACTIONS.CHALLENGE
	);
	const {
		groups,
		setGroups,
		handleAddGroup,
		handleAddCondition,
		handleRemoveCondition,
		handleConditionChange,
	} = useConditionGroups( {
		initialGroups: initialParsed,
		fieldOperators: CUSTOM_RULES_FIELD_OPERATORS,
	} );

	const {
		expression,
		expressionEditMode,
		parseErrorVisible,
		setParseErrorVisible,
		handleToggleExpressionEdit,
		handleExpressionChange,
		handleDiscard,
	} = useExpressionEditMode( {
		groups,
		setGroups,
		initialExpression: rule?.expression || '',
		initialEditMode:
			isReadOnly || ( !! rule?.expression && ! initialParsed.length ),
	} );
	const [ errors, setErrors ] = useState( {} );

	const createRule = useCreateCustomRuleMutation();
	const updateRule = useUpdateCustomRuleMutation();

	const isPending = createRule.isPending || updateRule.isPending;

	// What Save sends. While the builder owns the rule the expression is built
	// from its groups here: `expression` takes the built text only in an effect
	// after the first render, which is the render useDraftChanged keeps.
	const body = {
		name: name.trim(),
		action,
		expression: expressionEditMode ? expression : buildExpression( groups ),
	};
	const changed = useDraftChanged( body );
	// Save waits for a change to the rule. Create does not, so an empty draft
	// still answers with its validation marks.
	const canSave = ! isPending && ( isCreating || changed );

	const validate = () => {
		const errs = {};
		if ( ! name.trim() ) {
			errs.name = __( 'Name is required' );
		}
		if ( ! body.expression.trim() ) {
			// Built from the conditions, it is said where they are filled; typed
			// in the raw editor, on the editor.
			if ( expressionEditMode ) {
				errs.expression = REQUIRED.expression;
				errs.expressionFor = body.expression;
			} else {
				errs.conditions = REQUIRED.conditions;
			}
		}
		setErrors( errs );
		return ! errs.name && ! errs.expression && ! errs.conditions;
	};

	// The builder's error goes with any edit of the conditions, or a switch to
	// the raw editor.
	const clearingConditions =
		( handler ) =>
		( ...args ) => {
			setErrors( ( prev ) =>
				prev.conditions ? { ...prev, conditions: undefined } : prev
			);
			handler( ...args );
		};

	// The server refused the expression (`invalid_expression`): the box turns
	// red and the shared error toast says why — the border says where.
	const onError = ( error ) => {
		if ( 'invalid_expression' === error?.code ) {
			setErrors( ( prev ) => ( {
				...prev,
				expression: true,
				expressionFor: body.expression,
			} ) );
			focusInvalid();
		}
	};

	// An edit of the name answers its error; the expression's holds only while
	// the expression is still the one it was raised for.
	const changeName = ( value ) => {
		setName( value );
		setErrors( ( prev ) => ( { ...prev, name: undefined } ) );
	};
	const expressionInvalid =
		Boolean( errors.expression ) &&
		errors.expressionFor === body.expression;

	// The editor's form submit: Create or Save, or Enter in a field.
	const handleSubmit = ( event ) => {
		event?.preventDefault();
		if ( isReadOnly || ! canSave ) {
			return;
		}
		if ( ! validate() ) {
			focusInvalid();
			return;
		}

		// Failures surface via the global mutation error toast; the drawer stays
		// open on error so the user can retry.
		if ( isCreating ) {
			createRule.mutate( body, {
				onSuccess: () => {
					onClose();
				},
				onError,
			} );
		} else {
			updateRule.mutate(
				{ id: rule.id, data: body },
				{
					onSuccess: () => {
						onClose();
					},
					onError,
				}
			);
		}
	};

	return {
		formRef,
		isReadOnly,
		name,
		setName: changeName,
		nameError: errors.name || null,
		action,
		setAction,
		groups,
		expression,
		expressionEditMode,
		parseErrorVisible,
		setParseErrorVisible,
		expressionInvalid,
		// The client's sentence; a refusal from the server is said by the toast.
		expressionError:
			expressionInvalid && 'string' === typeof errors.expression
				? errors.expression
				: null,
		isPending,
		canSave,
		// Conditions that build no expression: said under the first condition's
		// part still to fill, where the rule is built.
		conditionsError: errors.conditions || null,
		handleToggleExpressionEdit: clearingConditions(
			handleToggleExpressionEdit
		),
		handleExpressionChange,
		handleDiscard,
		handleAddGroup: clearingConditions( handleAddGroup ),
		handleAddCondition: clearingConditions( handleAddCondition ),
		handleRemoveCondition: clearingConditions( handleRemoveCondition ),
		handleConditionChange: clearingConditions( handleConditionChange ),
		handleSubmit,
	};
};
