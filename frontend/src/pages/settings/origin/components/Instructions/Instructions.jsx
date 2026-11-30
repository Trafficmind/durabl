import styles from './styles.module.css';

// The steps of the Origin protection manual — Figma 11292:96830.
// Each step is its own row: badge + connecting line in one column,
// title/description/extra in the other, both stretched to THAT row's own
// content height. This must be per-row rather than one shared badges column
// spanning all steps — steps vary a lot in height (e.g. a step with a code
// snippet vs. a plain text step), and a single column of `flex: 1` line
// segments distributes space evenly across all gaps regardless of each step's
// actual height, so the badges drift out of line with their titles as soon as
// steps differ.
export const Stepper = ( { steps } ) => (
	<div className={ styles.stepper }>
		{ steps.map( ( step, index ) => (
			<div className={ styles.step } key={ index }>
				<div className={ styles.badgeColumn }>
					<div className={ styles.badge }>{ index + 1 }</div>
					{ index < steps.length - 1 && (
						<div className={ styles.line } />
					) }
				</div>
				<div className={ styles.stepContent }>
					<div className={ styles.stepText }>
						<p className={ styles.stepTitle }>{ step.title }</p>
						<p className={ styles.stepDescription }>
							{ step.description }
						</p>
					</div>
					{ step.extra }
					{ step.after && (
						<p className={ styles.stepDescription }>
							{ step.after }
						</p>
					) }
				</div>
			</div>
		) ) }
	</div>
);
