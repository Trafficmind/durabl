import { useState, useEffect, useRef } from '@wordpress/element';
import {
	FIELD_OPERATORS,
	DEFAULT_VALUES_BY_FIELD,
} from '../../../../constants';
import { parseExpression } from '../../../../utils';
import {
	buildExpression,
	emptyGroup,
	expressionLines,
	insertCondition,
	insertGroup,
	isMultiOperator,
	removeCondition as withoutCondition,
} from './conditionGroups';

export const useExpressionEditor = ( { expression, setExpression } ) => {
	const [ isManualEdit, setIsManualEdit ] = useState( false );
	const [ parseErrorVisible, setParseErrorVisible ] = useState( false );
	const [ conditionGroups, setConditionGroups ] = useState( () => [
		emptyGroup(),
	] );
	const [ conditionGroupsBackup, setConditionGroupsBackup ] =
		useState( null );

	// Track the last expression we built from conditionGroups so we can skip
	// re-parsing it back — prevents the expression↔groups feedback loop.
	const lastBuiltRef = useRef( '' );

	// Parse expression string → condition groups (only for external changes)
	useEffect( () => {
		if ( isManualEdit ) {
			return;
		}
		// Skip if this expression was just set by our own build — no need to re-parse
		if ( expression === lastBuiltRef.current ) {
			return;
		}
		if ( ! expression ) {
			setConditionGroups( [ emptyGroup() ] );
			return;
		}
		const parsed = parseExpression( expression );
		if ( parsed ) {
			setConditionGroups( parsed.length ? parsed : [ emptyGroup() ] );
		} else {
			// The builder cannot represent it: edit it as text, never rebuild it.
			setIsManualEdit( true );
		}
	}, [ expression ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Rebuild expression string whenever condition groups change (in UI mode)
	useEffect( () => {
		if ( isManualEdit ) {
			return;
		}
		// An expression the builder did not write and cannot read is left as it is;
		// the effect above switches to manual editing for it.
		if (
			expression &&
			expression !== lastBuiltRef.current &&
			! parseExpression( expression )
		) {
			return;
		}
		const built = buildExpression( conditionGroups );
		lastBuiltRef.current = built;
		if ( built !== expression ) {
			setExpression( built );
		}
	}, [ conditionGroups, isManualEdit ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// ── Handlers ──────────────────────────────────────────────────────────────

	const handleFieldChange = ( groupIdx, condIdx, field ) => {
		const operators = FIELD_OPERATORS[ field ] || [];
		setConditionGroups( ( prev ) => {
			const next = prev.map( ( g, gi ) =>
				gi !== groupIdx
					? g
					: {
							...g,
							conditions: g.conditions.map( ( c, ci ) =>
								ci !== condIdx
									? c
									: {
											field,
											operator: operators[ 0 ] || '',
											value:
												DEFAULT_VALUES_BY_FIELD[
													field
												] || '',
									  }
							),
					  }
			);
			return next;
		} );
	};

	const handleOperatorChange = ( groupIdx, condIdx, op ) => {
		setConditionGroups( ( prev ) =>
			prev.map( ( g, gi ) =>
				gi !== groupIdx
					? g
					: {
							...g,
							conditions: g.conditions.map( ( c, ci ) => {
								if ( ci !== condIdx ) {
									return c;
								}
								const wasMulti = isMultiOperator( c.operator );
								const nowMulti = isMultiOperator( op );
								let value = c.value;
								if ( wasMulti && ! nowMulti ) {
									value = Array.isArray( value )
										? value[ 0 ] || ''
										: value;
								}
								if ( ! wasMulti && nowMulti ) {
									value = value ? [ value ] : [];
								}
								return { ...c, operator: op, value };
							} ),
					  }
			)
		);
	};

	const handleValueChange = ( groupIdx, condIdx, val ) => {
		setConditionGroups( ( prev ) =>
			prev.map( ( g, gi ) =>
				gi !== groupIdx
					? g
					: {
							...g,
							conditions: g.conditions.map( ( c, ci ) =>
								ci !== condIdx ? c : { ...c, value: val }
							),
					  }
			)
		);
	};

	const addCondition = ( groupIdx, afterIdx ) =>
		setConditionGroups( ( prev ) =>
			insertCondition( prev, groupIdx, afterIdx )
		);

	const removeCondition = ( groupIdx, condIdx ) =>
		setConditionGroups( ( prev ) =>
			withoutCondition( prev, groupIdx, condIdx )
		);

	const addGroup = ( afterGroupIdx ) =>
		setConditionGroups( ( prev ) => insertGroup( prev, afterGroupIdx ) );

	const addConditionToLastGroup = () =>
		setConditionGroups( ( prev ) => {
			const lastGroupIdx = prev.length - 1;
			return insertCondition(
				prev,
				lastGroupIdx,
				prev[ lastGroupIdx ].conditions.length - 1
			);
		} );

	const appendGroup = () =>
		setConditionGroups( ( prev ) => insertGroup( prev ) );

	const handleEditToggle = () => {
		if ( ! isManualEdit ) {
			setConditionGroupsBackup( conditionGroups );
			setIsManualEdit( true );
		} else {
			const parsed = parseExpression( expression );
			if ( parsed ) {
				setConditionGroups( parsed );
				setIsManualEdit( false );
			} else {
				setParseErrorVisible( true );
			}
		}
	};

	const handleDiscardEdit = () => {
		if ( conditionGroupsBackup ) {
			setConditionGroups( conditionGroupsBackup );
			const built = buildExpression( conditionGroupsBackup );
			setExpression( built );
		}
		setIsManualEdit( false );
		setParseErrorVisible( false );
	};

	return {
		isManualEdit,
		parseErrorVisible,
		setParseErrorVisible,
		conditionGroups,
		handleFieldChange,
		handleOperatorChange,
		handleValueChange,
		addCondition,
		removeCondition,
		addGroup,
		addConditionToLastGroup,
		appendGroup,
		expressionLines: expressionLines( expression ),
		handleEditToggle,
		handleDiscardEdit,
	};
};
