import { __, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import {
	DownloadIcon,
	FileTextIcon,
	HistoryIcon,
	Trash2Icon,
} from 'assets/icons';
import { Badge } from 'components/Badge';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { boardStroke } from '../../../lib/iconStroke';
import { formatSize } from '../../databaseView';
import { backupTrigger } from './trigger';
import s from './styles.module.css';

// The row menu draws its icons at 20px with the board's 1.3px line.
// `FileTextIcon` is drawn on an 18-unit grid with a 1-unit stroke.
const MENU_ICON = 20;
const MENU_STROKE = boardStroke( MENU_ICON );
const FILE_STROKE = ( 1.3 * 18 ) / MENU_ICON;

/**
 * The row menu of one backup (Figma 10479:123699): the entries its hook offers
 * it (`backup.actions` — Restore, Download, View log and Delete, less the ones
 * not available now), in that order.
 *
 * @param {Object}   backup
 * @param {Object}   handlers
 * @param {Function} handlers.onRestore  `( id ) => void`, asks to restore
 * @param {Function} handlers.onDownload `( id ) => void`, downloads the file
 * @param {Function} handlers.onOpenLog  `( id ) => void`, opens the log
 * @param {Function} handlers.onDelete   `( id ) => void`, asks to delete
 * @return {Array} the `RowActionsMenu` items
 */
const menuItems = (
	backup,
	{ onRestore, onDownload, onOpenLog, onDelete }
) => {
	const MENU = {
		restore: {
			label: __( 'Restore' ),
			icon: (
				<HistoryIcon size={ MENU_ICON } strokeWidth={ MENU_STROKE } />
			),
			onClick: onRestore,
		},
		download: {
			label: __( 'Download' ),
			icon: (
				<DownloadIcon
					width={ MENU_ICON }
					height={ MENU_ICON }
					strokeWidth={ MENU_STROKE }
				/>
			),
			onClick: onDownload,
		},
		log: {
			label: __( 'View log' ),
			icon: (
				<FileTextIcon size={ MENU_ICON } strokeWidth={ FILE_STROKE } />
			),
			onClick: onOpenLog,
		},
		delete: {
			label: __( 'Delete' ),
			icon: <Trash2Icon size={ MENU_ICON } strokeWidth={ MENU_STROKE } />,
			onClick: onDelete,
		},
	};

	return backup.actions.map( ( kind ) => ( {
		key: kind,
		label: MENU[ kind ].label,
		icon: MENU[ kind ].icon,
		onClick: () => MENU[ kind ].onClick( backup.id ),
	} ) );
};

/**
 * The Available backups table's columns (Figma 10479:121591), as DataTable
 * takes them: Backup date, Trigger, Size, Tables and the row menu.
 *
 * @param {Object} handlers what the row menu does (see `menuItems`)
 * @return {Array} the column config
 */
export const backupColumns = ( handlers ) => [
	{
		key: 'date',
		header: __( 'Backup date' ),
		className: s.colDate,
		render: ( backup ) =>
			formatDateTimeStamp( backup.created_at, { seconds: false } ),
	},
	{
		key: 'trigger',
		header: __( 'Trigger' ),
		className: s.colTrigger,
		render: ( backup ) => {
			const { label, tone } = backupTrigger( backup );
			return <Badge tone={ tone }>{ label }</Badge>;
		},
	},
	{
		key: 'size',
		header: __( 'Size' ),
		className: s.colNumber,
		render: ( backup ) => formatSize( backup.bytes ),
	},
	{
		key: 'tables',
		header: __( 'Tables' ),
		className: s.colNumber,
		render: ( backup ) => backup.tables,
	},
	{
		key: 'actions',
		header: __( 'Actions' ),
		className: s.colActions,
		track: 'max-content',
		render: ( backup ) => (
			<RowActionsMenu
				label={ sprintf(
					/* translators: %s: a backup's date and time. */
					__( 'Actions for the backup from %s' ),
					formatDateTimeStamp( backup.created_at, { seconds: false } )
				) }
				items={ menuItems( backup, handlers ) }
			/>
		),
	},
];
