import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';
import { Button } from 'components/Button';
import s from './styles.module.css';

/*
 * The Site Information tables' columns (Compact board): the wide columns
 * share the width in the board's proportions, the short ones size to their
 * content (the shared framed table pads every cell 16px, which the board's
 * 60–170px tracks leave no room for), figures right-aligned, a placeholder
 * or an inactive status muted.
 */

const muted = ( text, isMuted ) => (
	<span className={ classNames( isMuted && s.muted ) }>{ text }</span>
);

export const TABLE_COLUMNS = [
	{
		key: 'name',
		header: __( 'Table' ),
		track: 'minmax( 0, 2fr )',
		truncate: true,
		render: ( r ) => r.name,
	},
	{
		key: 'engine',
		header: __( 'Engine' ),
		track: 'max-content',
		render: ( r ) => r.engine,
	},
	{
		key: 'rows',
		header: __( 'Rows' ),
		track: 'max-content',
		className: s.end,
		render: ( r ) => r.rows,
	},
	{
		key: 'size',
		header: __( 'Size' ),
		track: 'max-content',
		className: s.end,
		render: ( r ) => r.size,
	},
	{
		key: 'collation',
		header: __( 'Collation' ),
		track: 'minmax( 0, 1.2fr )',
		truncate: true,
		render: ( r ) => r.collation,
	},
	{
		key: 'updated',
		header: __( 'Updated' ),
		track: 'max-content',
		className: s.end,
		render: ( r ) => muted( r.updated, r.updatedMuted ),
	},
];

export const EXTENSION_COLUMNS = [
	{
		key: 'name',
		header: __( 'Extension' ),
		track: 'max-content',
		render: ( r ) => r.name,
	},
	{
		key: 'version',
		header: __( 'Version' ),
		track: 'max-content',
		render: ( r ) => r.version,
	},
	{
		key: 'detail',
		header: __( 'Details' ),
		track: 'minmax( 0, 1fr )',
		render: ( r ) => (
			<span className={ s.detail }>
				{ r.detail }
				{ r.protocols && (
					<span className={ s.protocols }>{ r.protocols }</span>
				) }
			</span>
		),
	},
	{
		key: 'status',
		header: __( 'Status' ),
		track: 'max-content',
		render: ( r ) => r.status,
	},
];

const status = {
	key: 'status',
	header: __( 'Status' ),
	track: 'max-content',
	render: ( r ) => muted( r.status, r.inactive ),
};

export const PACKAGE_COLUMNS = [
	{
		key: 'name',
		header: __( 'Name' ),
		track: 'minmax( 0, 1.2fr )',
		truncate: true,
		render: ( r ) => r.name,
	},
	{
		key: 'slug',
		header: __( 'Slug' ),
		track: 'minmax( 0, 1.4fr )',
		truncate: true,
		render: ( r ) => r.slug,
	},
	{
		key: 'version',
		header: __( 'Version' ),
		track: 'max-content',
		render: ( r ) => r.version,
	},
	status,
];

export const DROPIN_COLUMNS = [
	{
		key: 'name',
		header: __( 'Name' ),
		track: 'minmax( 0, 1.2fr )',
		truncate: true,
		render: ( r ) => r.name,
	},
	{
		key: 'description',
		header: __( 'Description' ),
		track: 'minmax( 0, 1.4fr )',
		truncate: true,
		render: ( r ) => r.description,
	},
	{
		key: 'version',
		header: __( 'Version' ),
		track: 'max-content',
		render: ( r ) => r.version,
	},
	status,
];

export const CRON_COLUMNS = [
	{
		key: 'next',
		header: __( 'Next run (UTC)' ),
		track: 'max-content',
		render: ( r ) => r.next,
	},
	{
		key: 'hook',
		header: __( 'Hook' ),
		track: 'minmax( 0, 1fr )',
		truncate: true,
		render: ( r ) => r.hook,
	},
];

export const HOOK_COLUMNS = [
	{
		key: 'hook',
		header: __( 'Hook' ),
		track: 'max-content',
		render: ( r ) => r.hook,
	},
	{
		key: 'priority',
		header: __( 'Priority' ),
		track: 'max-content',
		className: s.end,
		render: ( r ) => r.priority,
	},
	{
		key: 'owner',
		header: __( 'Class' ),
		track: 'minmax( 0, 1.4fr )',
		truncate: true,
		render: ( r ) => r.owner,
	},
	{
		key: 'fn',
		header: __( 'Function' ),
		track: 'minmax( 0, 1.1fr )',
		truncate: true,
		render: ( r ) => r.fn,
	},
	{
		key: 'source',
		header: __( 'Source' ),
		track: 'minmax( 0, 1fr )',
		truncate: true,
		render: ( r ) => r.source,
	},
];

/**
 * The Logs table's columns, its last one the file's Download.
 *
 * @param {Function} onDownload `(file) => void`
 * @return {Array<Object>} the columns
 */
export const logColumns = ( onDownload ) => [
	{
		key: 'file',
		header: __( 'File' ),
		track: 'minmax( 0, 1fr )',
		truncate: true,
		render: ( r ) => r.file,
	},
	{
		key: 'size',
		header: __( 'Size' ),
		track: 'max-content',
		className: s.end,
		render: ( r ) => r.size,
	},
	{
		key: 'modified',
		header: __( 'Last modified' ),
		track: 'max-content',
		render: ( r ) => r.modified,
	},
	{
		key: 'download',
		// Named for a screen reader only.
		header: <span className={ s.hiddenLabel }>{ __( 'Actions' ) }</span>,
		track: 'max-content',
		className: s.end,
		render: ( r ) => (
			<Button
				variant="link"
				onClick={ () => onDownload( r.file ) }
				ariaLabel={ sprintf(
					/* translators: %s: a log file's name. */
					__( 'Download %s' ),
					r.file
				) }
			>
				{ __( 'Download' ) }
			</Button>
		),
	},
];
