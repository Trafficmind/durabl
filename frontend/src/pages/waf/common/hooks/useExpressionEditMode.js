import { useState, useEffect } from '@wordpress/element';
import { buildExpression, parseExpression } from '../utils';

/**
 * Raw-expression edit mode shared by the WAF Custom Rules and Rate Limiting
 * drawer editors: sync builder → preview string, toggle into manual edit,
 * parse back into condition groups, and surface the parse-error confirm.
 *
 * @param {Object}   props
 * @param {Array}    props.groups              current condition groups
 * @param {Function} props.setGroups           group setter from useConditionGroups
 * @param {string}   [props.initialExpression] seed expression (existing rule text)
 * @param {boolean}  [props.initialEditMode]   open in raw-edit mode on mount
 */
export const useExpressionEditMode = ( {
	groups,
	setGroups,
	initialExpression = '',
	initialEditMode = false,
} ) => {
	const [ expression, setExpression ] = useState( initialExpression );
	const [ expressionEditMode, setExpressionEditMode ] =
		useState( initialEditMode );
	const [ expressionBackup, setExpressionBackup ] = useState( '' );
	const [ parseErrorVisible, setParseErrorVisible ] = useState( false );

	// While the visual builder owns the rule, keep the preview string in sync.
	useEffect( () => {
		if ( ! expressionEditMode ) {
			setExpression( buildExpression( groups ) );
		}
	}, [ groups, expressionEditMode ] );

	const handleToggleExpressionEdit = () => {
		if ( ! expressionEditMode ) {
			setExpressionBackup( expression );
			setExpressionEditMode( true );
		} else {
			const parsed = parseExpression( expression );
			if ( parsed.length ) {
				setGroups( parsed );
				setExpressionEditMode( false );
			} else {
				setParseErrorVisible( true );
			}
		}
	};

	const handleDiscard = () => {
		setExpression( expressionBackup );
		setExpressionEditMode( false );
		setParseErrorVisible( false );
	};

	return {
		expression,
		expressionEditMode,
		parseErrorVisible,
		setParseErrorVisible,
		handleToggleExpressionEdit,
		handleExpressionChange: setExpression,
		handleDiscard,
	};
};
