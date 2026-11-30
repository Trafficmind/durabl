import { createInterpolateElement } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import {
	BellOffIcon,
	ChevronRightIcon,
	FileTextIcon,
	TaskListIcon,
	TaskUpdatesIcon,
	TaskVulnerabilitiesIcon,
} from 'assets/icons';
import { PageCard } from 'components/PageCard';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { ConfirmModal } from 'components/ConfirmModal';
import { DataUnavailable } from 'components/DataUnavailable';
import { TruncatedLabel } from '../TruncatedLabel';
import { Badges, TaskGroups } from './securityTasksModel';
import { useSecurityTasks } from './hooks/useSecurityTasks';
import styles from './styles.module.css';

const EMPTY_FIGURE = '—';
const MENU_STROKE = ( 1.3 * 24 ) / 20;
const FILE_STROKE = ( 1.3 * 18 ) / 20;

const BADGE = {
	[ Badges.CRITICAL ]: {
		label: __( 'Critical' ),
		tone: styles.badgeCritical,
	},
	[ Badges.HIGH ]: { label: __( 'High' ), tone: styles.badgeHigh },
	[ Badges.MEDIUM ]: { label: __( 'Medium' ), tone: styles.badgeMedium },
	[ Badges.LOW ]: { label: __( 'Low' ), tone: styles.badgeLow },
	[ Badges.TODO ]: { label: __( 'To do' ), tone: styles.badgeTodo },
	[ Badges.DONE ]: { label: __( 'Done' ), tone: styles.badgeDone },
};

/**
 * A row's fix: a link where there is a page, a button otherwise, named by its
 * content. `hidden` keeps a mouse-only duplicate out of the tab order and the
 * accessibility tree.
 *
 * @param {Object}  props
 * @param {Object}  props.target       `{ label, href }`, `{ label, onClick }` or `{ label, disabled }`
 * @param {string}  props.className
 * @param {Node}    props.children
 * @param {boolean} [props.hidden]     a mouse-only duplicate
 * @param {string}  [props.heldNoteId] id of the element describing a disabled target
 * @param {?string} [props.fixNoteId]  id of the element naming an enabled target's fix
 */
const Target = ( {
	target,
	className,
	children,
	hidden = false,
	heldNoteId,
	fixNoteId,
} ) => {
	const a11y = hidden ? { 'aria-hidden': true, tabIndex: -1 } : {};
	const describedBy = hidden ? undefined : fixNoteId ?? undefined;
	if ( target.disabled ) {
		return (
			<button
				type="button"
				className={ `${ className } ${ styles.held }` }
				aria-disabled="true"
				aria-describedby={ hidden ? undefined : heldNoteId }
				{ ...a11y }
			>
				{ children }
			</button>
		);
	}
	return target.href ? (
		<a
			className={ className }
			href={ target.href }
			aria-describedby={ describedBy }
			{ ...a11y }
		>
			{ children }
		</a>
	) : (
		<button
			type="button"
			className={ className }
			onClick={ target.onClick }
			aria-describedby={ describedBy }
			{ ...a11y }
		>
			{ children }
		</button>
	);
};

// The Dashboard's row is one target for the mouse: a click anywhere opens its
// details, except on a control of its own (the title link, the ⋮ menu), which
// does its own thing. The keyboard reaches the same through the title link.
const openFromRow = ( event, open ) => {
	if ( event.target.closest( 'a, button, [role="menu"]' ) ) {
		return;
	}
	open();
};

/**
 * Security Tasks — what the site still has to fix and how far it is secured, read
 * from the site's real state. One design (Figma 10406:63257 on the Dashboard,
 * 10406:63259 + 10406:63296 on the Vulnerability Scanner); the scanner counts its
 * tasks rather than the resolved ones, and its "View all" brings the scan
 * results into view instead of leading to the scanner.
 *
 * @param {Object}    props
 * @param {string}    [props.variant]           `dashboard` (default) or `scanner`
 * @param {boolean}   [props.scanActive]        a scan is running on this page
 * @param {?Function} [props.onOpenScanResults] brings the scan results into view
 * @param {Object}    [props.actionDialogs]     dialog component by `action.type`
 * @param {string}    [props.unavailableText]   the page's own sentence for a failed read;
 *                                              the shared one when absent
 */
export const SecurityTasks = ( props ) => {
	const {
		loading,
		unavailable,
		ready,
		percent,
		openCount,
		figures,
		scanner,
		done,
		counted,
		scanPageUrl,
		confirmDismiss,
		rows,
		openScanResults,
		listRef,
		dialog,
		group,
		toggleGroup,
		scanning,
		scanNote,
		scanNoteId,
	} = useSecurityTasks( props );

	const tiles = [
		{
			key: TaskGroups.VULNERABILITIES,
			icon: <TaskVulnerabilitiesIcon />,
			tone: styles.tileCritical,
			value: figures[ TaskGroups.VULNERABILITIES ],
			label: __( 'Vulnerabilities' ),
			filterLabel: __( 'Show only vulnerabilities' ),
		},
		{
			key: TaskGroups.UPDATES,
			icon: <TaskUpdatesIcon />,
			tone: styles.tileCaution,
			value: figures[ TaskGroups.UPDATES ],
			label: __( 'Updates' ),
			filterLabel: __( 'Show only updates' ),
		},
		{
			key: TaskGroups.TASKS,
			icon: <TaskListIcon />,
			tone: styles.tileAccent,
			value: figures[ TaskGroups.TASKS ],
			label: __( 'Tasks' ),
			filterLabel: __( 'Show only tasks' ),
		},
	];

	const percentText =
		null !== percent &&
		createInterpolateElement(
			sprintf(
				/* translators: %d: percentage of tasks done */
				__( '<strong>%d%%</strong> secured' ),
				percent
			),
			{ strong: <strong /> }
		);

	const resolvedCount = sprintf(
		/* translators: 1: tasks done, 2: tasks counted towards the progress */
		__( '%1$d of %2$d resolved' ),
		done,
		counted
	);

	return (
		<PageCard
			className={ styles.frame }
			contentClassName={ `${ styles.card } ${
				scanner ? styles.scanner : ''
			}` }
		>
			<div className={ styles.head }>
				<div className={ styles.line }>
					<span className={ styles.titleGroup }>
						<span className={ styles.title }>
							{ __( 'Progress' ) }
						</span>
						{ ready && (
							<span className={ styles.titleCount }>
								{ resolvedCount }
							</span>
						) }
					</span>
					{ percentText && (
						<span className={ styles.percent }>
							{ percentText }
						</span>
					) }
				</div>
				<div
					className={ styles.track }
					role="progressbar"
					aria-label={ __( 'Security progress' ) }
					aria-valuemin={ 0 }
					aria-valuemax={ 100 }
					aria-valuenow={ percent ?? undefined }
				>
					<span
						className={ styles.fill }
						style={ { width: `${ percent ?? 0 }%` } }
					/>
				</div>
			</div>

			<div className={ styles.tiles }>
				{ tiles.map( ( tile ) => (
					<button
						key={ tile.key }
						type="button"
						className={ `${ styles.tile } ${
							group === tile.key ? styles.tileActive : ''
						}` }
						onClick={ () => toggleGroup( tile.key ) }
						aria-pressed={ group === tile.key }
						title={ tile.filterLabel }
					>
						<span
							className={ `${ styles.tileIcon } ${ tile.tone }` }
						>
							{ tile.icon }
						</span>
						<span className={ styles.tileValue }>
							{ tile.value ?? EMPTY_FIGURE }
						</span>
						<TruncatedLabel
							bare
							className={ styles.tileLabel }
							text={ tile.label }
						/>
					</button>
				) ) }
			</div>

			<div className={ styles.section }>
				{ ready && (
					<div className={ styles.listHead }>
						<TruncatedLabel
							bare
							className={ styles.listTitle }
							text={ sprintf(
								/* translators: %d: number of open security tasks */
								_n(
									'%d security finding requires your attention',
									'%d security findings require your attention',
									openCount
								),
								openCount
							) }
						/>
						{ openScanResults && (
							<button
								type="button"
								className={ styles.viewAllLink }
								onClick={ openScanResults }
							>
								{ __( 'View all' ) }
								<ChevronRightIcon size={ 20 } />
							</button>
						) }
						{ ! scanner && scanPageUrl && (
							<a
								className={ styles.viewAllLink }
								href={ scanPageUrl }
							>
								{ __( 'View all' ) }
								<ChevronRightIcon size={ 20 } />
							</a>
						) }
					</div>
				) }
				{ unavailable && (
					<div className={ styles.empty }>
						<DataUnavailable text={ props.unavailableText } />
					</div>
				) }
				{ loading && (
					<div className={ styles.empty }>{ __( 'Loading…' ) }</div>
				) }
				{ ready && group && 0 === rows.length && (
					<div className={ styles.empty }>
						{ __( 'No tasks in this group' ) }
					</div>
				) }
				{ ready && rows.length > 0 && (
					<ul ref={ listRef } className={ styles.list }>
						{ rows.map( ( row ) => {
							const badge = BADGE[ row.badge ] ?? BADGE.low;
							const textClass = `${ styles.text } ${
								row.muted ? styles.textMuted : ''
							}`;
							return (
								// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions
								<li
									key={ row.key }
									className={ `${ styles.row } ${
										row.viewDetails ? styles.rowLink : ''
									}` }
									onClick={
										row.viewDetails
											? ( event ) =>
													openFromRow(
														event,
														row.viewDetails
													)
											: undefined
									}
								>
									<span
										className={ `${ styles.badge } ${ badge.tone }` }
									>
										{ badge.label }
									</span>
									{ row.chevron ? (
										<Target
											target={ row.chevron }
											className={ `${ textClass } ${ styles.textLink }` }
											heldNoteId={ scanNoteId }
											fixNoteId={ row.fixId }
										>
											{ /* The link clips, so the label
											     inside it fills it and is the
											     box the hover text measures. Its
											     card names the fix, or why a
											     held title waits. */ }
											<TruncatedLabel
												bare
												className={ styles.textLabel }
												text={ row.title }
												note={
													row.chevron.disabled
														? scanNote
														: row.fix ?? undefined
												}
											/>
										</Target>
									) : (
										<TruncatedLabel
											bare
											className={ textClass }
											text={ row.title }
										/>
									) }
									{ /* The card is not announced: the fix
									     describes the title from here. */ }
									{ row.fix && (
										<span id={ row.fixId } hidden>
											{ row.fix }
										</span>
									) }
									<span className={ styles.menu }>
										{ ( row.viewDetails || row.ignore ) && (
											<RowActionsMenu
												label={ row.menuLabel }
												items={ [
													row.viewDetails && {
														key: 'details',
														label: __(
															'View details'
														),
														icon: (
															<FileTextIcon
																size={ 20 }
																strokeWidth={
																	FILE_STROKE
																}
															/>
														),
														onClick:
															row.viewDetails,
													},
													row.ignore && {
														key: 'ignore',
														label: __( 'Ignored' ),
														icon: (
															<BellOffIcon
																size={ 20 }
																strokeWidth={
																	MENU_STROKE
																}
															/>
														),
														onClick: row.ignore,
													},
												].filter( Boolean ) }
											/>
										) }
									</span>
								</li>
							);
						} ) }
					</ul>
				) }

				{ scanning && (
					<span id={ scanNoteId } className={ styles.srOnly }>
						{ scanNote }
					</span>
				) }
			</div>
			{ dialog && (
				<dialog.Component
					issue={ dialog.issue }
					onClose={ dialog.onClose }
				/>
			) }
			{ confirmDismiss && (
				<ConfirmModal
					open
					title={ confirmDismiss.title }
					confirmLabel={ confirmDismiss.confirmLabel }
					confirmVariant="danger"
					onConfirm={ confirmDismiss.onConfirm }
					onCancel={ confirmDismiss.onCancel }
				>
					{ confirmDismiss.body.map( ( sentence ) => (
						<span key={ sentence }>{ sentence }</span>
					) ) }
				</ConfirmModal>
			) }
		</PageCard>
	);
};
