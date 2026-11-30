import { Fragment } from '@wordpress/element';
import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { ExpressionParseErrorModal } from 'components/ExpressionParseErrorModal';
import { TextArea } from 'components/TextArea';
import { useExpressionEditor } from './hooks/useExpressionEditor';
import ConditionRow from './ConditionRow';
import s from './styles.module.css';

// The expression's mode switch. Both labels are translated up front and the
// current one picked by key (see frontend/CLAUDE.md → i18n).
const EXPRESSION_TOGGLE = {
	edit: __( 'Edit expression' ),
	back: __( 'Back' ),
};

const EMPTY_EXPRESSION_HINT = __( 'Add conditions to build the expression' );

const Connector = ( { label, or = false } ) => (
	<div className={ classNames( s.connector, or && s.connectorOr ) }>
		<span className={ s.connectorPill }>{ label }</span>
		<span className={ s.connectorLine } />
	</div>
);

const ExpressionLines = ( { lines } ) => (
	<div className={ s.lines }>
		{ ( lines.length ? lines : [ null ] ).map( ( line, index ) => (
			<Fragment key={ index }>
				<span className={ s.lineNumber } aria-hidden="true">
					{ index + 1 }
				</span>
				<span
					className={ null === line ? s.lineTextEmpty : s.lineText }
				>
					{ null === line ? EMPTY_EXPRESSION_HINT : line }
				</span>
			</Fragment>
		) ) }
	</div>
);

const ExpressionEditor = ( { expression, setExpression } ) => {
	const {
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
		expressionLines,
		handleEditToggle,
		handleDiscardEdit,
	} = useExpressionEditor( { expression, setExpression } );

	return (
		<div className={ s.editor }>
			{ ! isManualEdit && (
				<div className={ s.builder }>
					{ conditionGroups.map( ( group, groupIndex ) => (
						<Fragment key={ groupIndex }>
							{ groupIndex > 0 && <Connector label="OR" or /> }
							<div className={ s.group }>
								{ group.conditions.map( ( cond, condIndex ) => (
									<Fragment
										key={ `${ groupIndex }-${ condIndex }` }
									>
										{ condIndex > 0 && (
											<Connector label="AND" />
										) }
										<ConditionRow
											cond={ cond }
											groupIdx={ groupIndex }
											condIdx={ condIndex }
											onFieldChange={ handleFieldChange }
											onOperatorChange={
												handleOperatorChange
											}
											onValueChange={ handleValueChange }
											onAddCondition={ addCondition }
											onAddGroup={ addGroup }
											onRemove={ removeCondition }
										/>
									</Fragment>
								) ) }
							</div>
						</Fragment>
					) ) }

					<div className={ s.addRow }>
						<Button
							variant="secondary"
							size="lg"
							onClick={ addConditionToLastGroup }
						>
							{ __( 'And' ) }
						</Button>
						<Button
							variant="secondary"
							size="lg"
							onClick={ appendGroup }
						>
							{ __( 'Or' ) }
						</Button>
					</div>
				</div>
			) }

			<div className={ s.expression }>
				<div className={ s.expressionHead }>
					<span className={ s.expressionLabel }>
						{ __( 'Expression' ) }
					</span>
					<Button variant="link" onClick={ handleEditToggle }>
						{ EXPRESSION_TOGGLE[ isManualEdit ? 'back' : 'edit' ] }
					</Button>
				</div>
				{ isManualEdit ? (
					<div className={ s.manual }>
						<TextArea
							rows={ 6 }
							size="lg"
							ariaLabel={ __( 'Expression' ) }
							value={ expression }
							onChange={ setExpression }
						/>
					</div>
				) : (
					<ExpressionLines lines={ expressionLines } />
				) }
			</div>

			<ExpressionParseErrorModal
				open={ parseErrorVisible }
				title={ __(
					'The caching rule expression could not be parsed'
				) }
				onDiscard={ handleDiscardEdit }
				onClose={ () => setParseErrorVisible( false ) }
			/>
		</div>
	);
};

export default ExpressionEditor;
