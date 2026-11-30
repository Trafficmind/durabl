import { useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { buildExpression, parseExpression } from '../../../../common/utils';
import { useConditionGroups } from '../../../../common/hooks/useConditionGroups';
import { useDraftChanged } from '../../../../common/hooks/useDraftChanged';
import { useExpressionEditMode } from '../../../../common/hooks/useExpressionEditMode';
import {
	RATE_LIMIT_WAF_TYPES,
	RATE_LIMIT_FIELD_OPERATORS,
	LIMIT_RULE_ACTIONS,
	contentTypeOptions,
	requestsIntervalTimeOptions,
	actionTimeOptions,
} from '../../../../constants';
import {
	useCreateRateLimitMutation,
	useUpdateRateLimitMutation,
} from '../../../hooks/useRateLimitsApi';

export const useEditRateLimitRule = ( { rule, isCreating, onClose } ) => {
	// A refused Create or Save puts the focus on the first field it marked.
	const { ref: formRef, focusInvalid } = useFocusFirstInvalid();
	const [ name, setName ] = useState( rule?.name || '' );
	const [ scopeType, setScopeType ] = useState(
		rule?.scope_type || RATE_LIMIT_WAF_TYPES.DOMAIN
	);
	const [ action, setAction ] = useState(
		rule?.threshold_action || LIMIT_RULE_ACTIONS.BLOCK
	);
	const [ threshold, setThreshold ] = useState(
		String( rule?.threshold ?? '' )
	);
	const [ thresholdInterval, setThresholdInterval ] = useState(
		rule?.threshold_interval ?? '10s'
	);
	const [ actionDuration, setActionDuration ] = useState(
		rule?.action_duration ?? '10m'
	);
	const [ contentTypes, setContentTypes ] = useState( () => {
		if ( ! rule?.content_types ) {
			return [];
		}
		if ( Array.isArray( rule.content_types ) ) {
			return rule.content_types.filter( Boolean );
		}
		return String( rule.content_types ).split( ',' ).filter( Boolean );
	} );

	const {
		groups,
		setGroups,
		handleAddGroup,
		handleAddCondition,
		handleRemoveCondition,
		handleConditionChange,
	} = useConditionGroups( {
		initialGroups: rule?.expression
			? parseExpression( rule.expression )
			: [],
		fieldOperators: RATE_LIMIT_FIELD_OPERATORS,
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
	} );
	const [ errors, setErrors ] = useState( {} );

	const createRule = useCreateRateLimitMutation();
	const updateRule = useUpdateRateLimitMutation();
	const isPending = createRule.isPending || updateRule.isPending;

	// What Save sends. The expression goes only with the Custom Expression
	// scope; while the builder owns it, it is built from the groups.
	const body = {
		name: name.trim(),
		scope_type: scopeType,
		threshold_action: action,
		expression:
			scopeType === RATE_LIMIT_WAF_TYPES.EXPRESSION
				? expressionEditMode
					? expression
					: buildExpression( groups )
				: '',
		content_types: contentTypes,
		threshold: Number( threshold ),
		threshold_interval: thresholdInterval,
		action_duration: actionDuration,
	};
	// The resource types are a set: the select appends a ticked one at the
	// end, so unticking and ticking one again only reorders them.
	const changed = useDraftChanged( {
		...body,
		content_types: [ ...contentTypes ].sort(),
	} );
	// Save waits for a change to the rule. Create does not, so an empty draft
	// still answers with its validation marks.
	const canSave = ! isPending && ( isCreating || changed );

	const validate = () => {
		const errs = {};
		if ( ! name.trim() ) {
			errs.name = __( 'Name is required' );
		}
		if (
			! threshold ||
			! Number.isInteger( Number( threshold ) ) ||
			Number( threshold ) < 1
		) {
			errs.threshold = __( 'Valid threshold required (minimum 1)' );
		}
		if (
			scopeType === RATE_LIMIT_WAF_TYPES.EXPRESSION &&
			! expressionEditMode &&
			! buildExpression( groups ).trim()
		) {
			// Built from the conditions: said where they are filled, in the
			// words the empty preview already uses.
			errs.conditions = __(
				'Add conditions to build your rule expression'
			);
		}
		setErrors( errs );
		return ! errs.name && ! errs.threshold && ! errs.conditions;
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

	// The server refused the expression (`invalid_expression`, an empty or
	// unreadable one in the raw editor): the box turns red and the shared error
	// toast says why — the border says where.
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

	// An edit of the name or the threshold answers its error; the expression's
	// holds only while the expression is still the one it was raised for.
	const changeName = ( value ) => {
		setName( value );
		setErrors( ( prev ) => ( { ...prev, name: undefined } ) );
	};
	const changeThreshold = ( value ) => {
		setThreshold( value );
		setErrors( ( prev ) => ( { ...prev, threshold: undefined } ) );
	};
	const expressionInvalid =
		Boolean( errors.expression ) &&
		errors.expressionFor === body.expression;

	// The editor's form submit: Create or Save, or Enter in a field.
	const handleSubmit = ( event ) => {
		event?.preventDefault();
		if ( ! canSave ) {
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
		name,
		setName: changeName,
		nameError: errors.name || null,
		scopeType,
		setScopeType,
		action,
		setAction,
		threshold,
		setThreshold: changeThreshold,
		thresholdError: errors.threshold || null,
		thresholdInterval,
		setThresholdInterval,
		actionDuration,
		setActionDuration,
		contentTypes,
		setContentTypes,
		groups,
		expression,
		expressionEditMode,
		parseErrorVisible,
		setParseErrorVisible,
		expressionInvalid,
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
		contentTypeOptions,
		requestsIntervalTimeOptions,
		actionTimeOptions,
	};
};
