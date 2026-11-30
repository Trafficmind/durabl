import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';
import { CheckIcon, ChevronRightIcon } from 'assets/icons';
import { NoData } from 'components/NoData';
import { TruncatedLabel } from 'components/TruncatedLabel';

import { Priorities, useSignInTodo } from './hooks/useSignInTodo';
import styles from './styles.module.css';

const BADGE = {
	[ Priorities.HIGH ]: { label: __( 'High' ), className: styles.high },
	[ Priorities.MEDIUM ]: { label: __( 'Medium' ), className: styles.medium },
	[ Priorities.TODO ]: { label: __( 'To do' ), className: styles.todo },
};

// A task's priority and its two lines, the same in a button row and a static one.
const TaskContent = ( { task } ) => {
	const badge = BADGE[ task.priority ];

	return (
		<>
			<TruncatedLabel
				bare
				className={ classNames( styles.badge, badge?.className ) }
				id={ task.priorityId }
				text={ badge?.label }
			/>
			<span className={ styles.text }>
				<TruncatedLabel
					bare
					className={ styles.name }
					text={ task.title }
				/>
				{ task.description && (
					<TruncatedLabel
						bare
						className={ styles.description }
						id={ task.descriptionId }
						text={ task.description }
					/>
				) }
			</span>
		</>
	);
};

/**
 * Login Security → Settings → To do (Figma 11314:247298): the open
 * recommendations, most urgent first, each a row with its priority, a sentence
 * and a chevron. The whole row is the one control; see `useSignInTodo` for what
 * each does. A row whose change is already in the draft shows "Save to apply"
 * instead of the chevron and is inert, since the Settings tab's Save stores it.
 */
export const SignInTodo = () => {
	const {
		isLoading,
		hasData,
		unavailable,
		tasks,
		done,
		total,
		percent,
		handleAction,
	} = useSignInTodo();

	return (
		<section className={ styles.card }>
			<div className={ styles.head }>
				<h2 className={ styles.title }>{ __( 'To do' ) }</h2>
				{ ! isLoading && hasData && (
					<span className={ styles.count }>
						<span
							className={ styles.track }
							role="progressbar"
							aria-valuemin={ 0 }
							aria-valuemax={ total }
							aria-valuenow={ done }
							aria-label={ __( 'To do' ) }
						>
							<span
								className={ styles.fill }
								style={ { width: `${ percent }%` } }
							/>
						</span>
						<span className={ styles.countLabel }>
							{ sprintf(
								/* translators: 1: tasks done, 2: all tasks */
								__( '%1$d of %2$d done' ),
								done,
								total
							) }
						</span>
					</span>
				) }
			</div>
			{ /* While the checklist loads, the empty state's box holds its place
			     with one line, so the card does not change shape. */ }
			{ isLoading && (
				<div className={ styles.allDone }>
					<span className={ styles.muted }>{ __( 'Loading…' ) }</span>
				</div>
			) }
			{ ! isLoading && unavailable && (
				<div className={ styles.allDone }>
					<NoData unavailable />
				</div>
			) }
			{ ! isLoading && hasData && tasks.length > 0 && (
				<ul className={ styles.list }>
					{ tasks.map( ( task ) => (
						<li key={ task.key } className={ styles.item }>
							{ task.clickable ? (
								<button
									type="button"
									className={ classNames(
										styles.row,
										styles.action
									) }
									disabled={ task.disabled }
									aria-label={ task.ariaLabel }
									aria-describedby={ task.describedBy }
									onClick={ ( event ) =>
										handleAction( task, event )
									}
								>
									<TaskContent task={ task } />
									{ task.stagedLabel ? (
										<span className={ styles.staged }>
											{ task.stagedLabel }
										</span>
									) : (
										<span
											className={ styles.chevron }
											aria-hidden="true"
										>
											{ /* Figma's 1.3px stroke in a
											     20px box: 1.56 in the
											     glyph's 24-unit one. */ }
											<ChevronRightIcon
												size={ 20 }
												strokeWidth={ 1.56 }
											/>
										</span>
									) }
								</button>
							) : (
								<div className={ styles.row }>
									<TaskContent task={ task } />
								</div>
							) }
						</li>
					) ) }
				</ul>
			) }
			{ ! isLoading && hasData && 0 === tasks.length && (
				<div className={ styles.allDone }>
					<span className={ styles.allDoneTile } aria-hidden="true">
						<CheckIcon size={ 20 } />
					</span>
					<span className={ styles.allDoneTitle }>
						{ __( 'No open tasks' ) }
					</span>
					<span className={ styles.muted }>
						{ __(
							'Two-factor authentication is fully configured'
						) }
					</span>
				</div>
			) }
		</section>
	);
};
