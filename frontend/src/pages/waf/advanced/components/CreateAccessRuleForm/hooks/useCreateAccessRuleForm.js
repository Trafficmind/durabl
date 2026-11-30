import { useState } from '@wordpress/element';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { __ } from 'lib/i18n';
import {
	RULE_TYPES,
	RULE_TYPE_LABELS,
	RULE_ACTIONS,
	RULE_ACTION_LABELS,
	RULE_SCOPES,
} from '../../../../constants';
import { useCreateWAFAccessRuleMutation } from '../../../hooks/useIPAccessRulesApi';

const ruleTypeOptions = Object.values( RULE_TYPES ).map( ( t ) => ( {
	value: t,
	label: RULE_TYPE_LABELS[ t ],
} ) );

const ruleActionOptions = Object.values( RULE_ACTIONS ).map( ( a ) => ( {
	value: a,
	label: RULE_ACTION_LABELS[ a ],
} ) );

// Looked up by type, never chosen by a ternary between two `__()` calls.
// The server's refusals of the value itself (`AccessRulesService`): the field
// turns red and the shared error toast carries the server's sentence — the
// border says where, the toast says why.
const VALUE_REFUSALS = [ 'invalid_ip', 'invalid_subnet', 'subnet_too_wide' ];

const VALUE_PLACEHOLDERS = {
	[ RULE_TYPES.IP ]: __( 'e.g. 185.220.101.24 or 192.168.0.0/24' ),
	[ RULE_TYPES.SUBNET ]: __( 'e.g. 192.168.0.0/24 or 2001:db8::/32' ),
};

export const useCreateAccessRuleForm = ( { onRuleCreated, onClose } ) => {
	// A refused Create focuses the first field it marked.
	const { ref: formRef, focusInvalid } = useFocusFirstInvalid();
	const [ configurationType, setConfigurationType ] = useState(
		RULE_TYPES.IP
	);
	const [ configurationValue, setConfigurationValue ] = useState( '' );
	const [ action, setAction ] = useState( RULE_ACTIONS.BLOCK );
	const [ notes, setNotes ] = useState( '' );
	const [ errors, setErrors ] = useState( {} );

	const createRule = useCreateWAFAccessRuleMutation();

	// An edit of the value, or a new type (which empties it), answers its error.
	const changeValue = ( value ) => {
		setConfigurationValue( value );
		setErrors( ( prev ) => ( { ...prev, configurationValue: undefined } ) );
	};

	const validate = () => {
		const errs = {};
		if ( ! configurationValue.trim() ) {
			errs.configurationValue = __( 'Value is required' );
		}
		setErrors( errs );
		return Object.keys( errs ).length === 0;
	};

	const handleSubmit = ( e ) => {
		e.preventDefault();
		if ( ! validate() ) {
			focusInvalid();
			return;
		}
		createRule.mutate(
			{
				configuration_type: configurationType,
				configuration_value: configurationValue.trim(),
				action,
				scope: RULE_SCOPES.ZONE,
				notes: notes.trim(),
			},
			{
				onSuccess: () => {
					onRuleCreated();
					onClose();
				},
				onError: ( error ) => {
					if ( VALUE_REFUSALS.includes( error?.code ) ) {
						setErrors( ( prev ) => ( {
							...prev,
							configurationValue: true,
						} ) );
						focusInvalid();
					}
				},
			}
		);
	};

	return {
		formRef,
		configurationType,
		setConfigurationType,
		configurationValue,
		setConfigurationValue: changeValue,
		action,
		setAction,
		notes,
		setNotes,
		// The value is invalid: the client's sentence (`valueError`), or a value
		// the server refused, which the toast explains.
		valueInvalid: Boolean( errors.configurationValue ),
		valueError:
			'string' === typeof errors.configurationValue
				? errors.configurationValue
				: null,
		valuePlaceholder: VALUE_PLACEHOLDERS[ configurationType ],
		isPending: createRule.isPending,
		handleSubmit,
		ruleTypeOptions,
		ruleActionOptions,
	};
};
