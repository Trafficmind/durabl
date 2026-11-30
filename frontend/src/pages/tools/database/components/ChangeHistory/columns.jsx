import { __, _n, sprintf } from 'lib/i18n';
import { formatCount } from 'lib/format';
import {
	ArrowRightIcon,
	DatabaseLucideIcon,
	FileTextIcon,
	RotateCcwIcon,
} from 'assets/icons';
import { Badge, BadgeTones } from 'components/Badge';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { boardStroke } from '../../../lib/iconStroke';
import s from './styles.module.css';

const STATUS = {
	applied: { label: __( 'Applied' ), tone: BadgeTones.SUCCESS },
	undone: { label: __( 'Undone' ), tone: BadgeTones.SILVER },
	restored: { label: __( 'Backup restored' ), tone: BadgeTones.SILVER },
	failed: { label: __( 'Failed' ), tone: BadgeTones.CAUTION },
};

// The board draws the menu icons at 20px with its 1.3px line. `file-text` is
// drawn on an 18-unit box, the other two are 24-unit Lucide icons.
const MENU_ICON = 20;
const MENU_STROKE = boardStroke( MENU_ICON );
const FILE_STROKE = boardStroke( MENU_ICON, 18 );

const ARROW = 20;

const affectedText = ( change ) =>
	sprintf(
		/* translators: 1: number of rows, 2: number of tables, e.g. "1,204 rows" and "6 tables". */
		__( '%1$s · %2$s' ),
		sprintf(
			/* translators: %s: number of rows. */
			_n( '%s row', '%s rows', change.rows ),
			formatCount( change.rows )
		),
		sprintf(
			/* translators: %d: number of database tables. */
			_n( '%d table', '%d tables', change.tables ),
			change.tables
		)
	);

/**
 * The Change history table's columns (Figma 10479:123740), as DataTable takes
 * them. A row's menu lists the actions its hook offers it (`actions`), in that
 * order.
 *
 * @param {Object}   handlers
 * @param {Function} handlers.onUndo    `( id ) => void`, asks to undo
 * @param {Function} handlers.onRestore `( id ) => void`, asks to restore the backup
 * @param {Function} handlers.onLog     `( id ) => void`, opens the log
 * @return {Array} the column config
 */
export const historyColumns = ( { onUndo, onRestore, onLog } ) => {
	const MENU = {
		undo: {
			label: __( 'Undo' ),
			icon: (
				<RotateCcwIcon size={ MENU_ICON } strokeWidth={ MENU_STROKE } />
			),
			onClick: onUndo,
		},
		restore: {
			label: __( 'Restore backup' ),
			icon: (
				<DatabaseLucideIcon
					size={ MENU_ICON }
					strokeWidth={ MENU_STROKE }
				/>
			),
			onClick: onRestore,
		},
		log: {
			label: __( 'View log' ),
			icon: (
				<FileTextIcon size={ MENU_ICON } strokeWidth={ FILE_STROKE } />
			),
			onClick: onLog,
		},
	};

	return [
		{
			key: 'date',
			header: __( 'Date' ),
			// Never narrower than its date, in tabular figures.
			track: 'minmax( max-content, 1fr )',
			render: ( change ) => (
				<TruncatedLabel
					bare
					className={ s.text }
					text={ change.date }
				/>
			),
		},
		{
			key: 'change',
			header: __( 'Change' ),
			render: ( change ) => (
				<span className={ s.change }>
					<TruncatedLabel
						bare
						className={ s.text }
						text={ change.find }
					/>
					<ArrowRightIcon
						width={ ARROW }
						height={ ARROW }
						strokeWidth={ boardStroke( ARROW ) }
						className={ s.arrow }
						aria-hidden="true"
					/>
					<TruncatedLabel
						bare
						className={ s.text }
						text={ change.replace }
					/>
				</span>
			),
		},
		{
			key: 'affected',
			header: __( 'Affected' ),
			className: s.colAffected,
			render: ( change ) => (
				<TruncatedLabel
					bare
					className={ s.text }
					text={ affectedText( change ) }
				/>
			),
		},
		{
			key: 'status',
			header: __( 'Status' ),
			className: s.colCenter,
			render: ( change ) => (
				<Badge tone={ STATUS[ change.status ]?.tone }>
					{ STATUS[ change.status ]?.label ?? change.status }
				</Badge>
			),
		},
		{
			key: 'actions',
			header: __( 'Actions' ),
			className: s.colCenter,
			track: 'max-content',
			render: ( change ) => (
				<RowActionsMenu
					label={ __( 'Replacement actions' ) }
					items={ change.actions.map( ( kind ) => ( {
						key: kind,
						label: MENU[ kind ].label,
						icon: MENU[ kind ].icon,
						onClick: () => MENU[ kind ].onClick( change.id ),
					} ) ) }
				/>
			),
		},
	];
};
