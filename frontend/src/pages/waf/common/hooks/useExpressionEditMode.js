import { useState, useEffect } from '@wordpress/element';
import { buildExpression, parseExpression } from '../utils';
import { fitsBuilder } from './conditionGroups';

/**
 * Raw-expression edit mode shared by the WAF Custom Rules and Rate Limiting
 * drawer editors: sync builder → preview string, toggle into manual edit,
 * parse back into condition groups, and surface the parse-error confirm.
 *
 * The switch back to the builder loads the typed expression only when it
 * parses and, given `fieldOperators`, only when the builder offers every
 * condition's field and that field's operator ({@link fitsBuilder}). Otherwise
 * the editor stays in raw mode and the parse-error confirm opens;
 * `builderRefused` tells an expression that parsed but does not fit the builder
 * from one that did not parse.
 *
 * @param {Object}   props
 * @param {Array}    props.groups              current condition groups
 * @param {Function} props.setGroups           group setter from useConditionGroups
 * @param {string}   [props.initialExpression] seed expression (existing rule text)
 * @param {boolean}  [props.initialEditMode]   open in raw-edit mode on mount
 * @param {Object}   [props.fieldOperators]    field → the operators the builder offers
 */
export const useExpressionEditMode = ( {
	groups,
	setGroups,
	initialExpression = '',
	initialEditMode = false,
	fieldOperators,
} ) => {
	const [ expression, setExpression ] = useState( initialExpression );
	const [ expressionEditMode, setExpressionEditMode ] =
		useState( initialEditMode );
	const [ expressionBackup, setExpressionBackup ] = useState( '' );
	const [ parseErrorVisible, setParseErrorVisible ] = useState( false );
	const [ builderRefused, setBuilderRefused ] = useState( false );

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
			const refused =
				parsed.length > 0 &&
				!! fieldOperators &&
				! fitsBuilder( parsed, fieldOperators );
			if ( parsed.length && ! refused ) {
				setGroups( parsed );
				setExpressionEditMode( false );
			} else {
				setBuilderRefused( refused );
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
		builderRefused,
		handleToggleExpressionEdit,
		handleExpressionChange: setExpression,
		handleDiscard,
	};
};
