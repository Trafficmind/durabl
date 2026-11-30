import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { recordKey, recordSource, recordTargets } from 'lib/auditLog';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { RowExpander } from '../../../components/RowExpander';
import { CATEGORY_LABEL, SOURCE_LABEL } from '../../display';
import s from './styles.module.css';

const NONE = '—';

// Lines stacked in one cell, one per value, or a dash for none.
const Lines = ( { values } ) =>
	values.length > 0 ? (
		values.map( ( value, i ) => (
			<TruncatedLabel
				bare
				className={ s.cellText }
				key={ i }
				text={ value }
			/>
		) )
	) : (
		<TruncatedLabel bare className={ s.cellText } text={ NONE } />
	);

/**
 * The Recent events table's columns (Figma "Tools-Audit Log"), as DataTable
 * takes them.
 *
 * @param {Object}   props
 * @param {?string}  props.openId   the open record's key (`recordKey()`)
 * @param {Function} props.onToggle `( key ) => void`, opens or closes a record
 * @return {Array} the column config
 */
export const eventColumns = ( { openId, onToggle } ) => [
	{
		// No title: the row's expand control. Its wrapper also carries the
		// row's state, which the stylesheet reads to tint the whole row.
		key: 'expand',
		header: '',
		className: s.colExpand,
		render: ( record ) => {
			const key = recordKey( record );
			const open = key === openId;
			return (
				<span
					className={ classNames(
						s.expandCell,
						open && s.rowExpanded
					) }
				>
					<RowExpander
						expanded={ open }
						onClick={ () => onToggle( key ) }
						label={ __( 'Event details' ) }
					/>
				</span>
			);
		},
	},
	{
		key: 'time',
		header: __( 'Time' ),
		className: s.colTime,
		headClassName: s.headCell,
		cellClassName: s.cellText,
		truncate: true,
		render: ( record ) => formatDateTimeStamp( record.created_at ),
	},
	{
		key: 'event',
		header: __( 'Event' ),
		className: s.colEvent,
		headClassName: s.headCell,
		render: ( record ) => (
			<Lines
				values={ ( record.events ?? [] ).map(
					( event ) => event.label
				) }
			/>
		),
	},
	{
		key: 'user',
		header: __( 'User' ),
		className: s.colUser,
		headClassName: s.headCell,
		cellClassName: s.cellText,
		truncate: true,
		render: ( record ) => record.actor?.user || NONE,
	},
	{
		key: 'ip',
		header: __( 'IP address' ),
		className: s.colIp,
		headClassName: s.headCell,
		render: ( record ) => (
			<>
				<TruncatedLabel
					bare
					className={ s.cellText }
					text={ record.actor?.ip || NONE }
				/>
				<TruncatedLabel
					bare
					className={ s.cellSecondary }
					text={ record.actor?.country || NONE }
				/>
			</>
		),
	},
	{
		key: 'target',
		header: __( 'Target' ),
		className: s.colTarget,
		headClassName: s.headCell,
		render: ( record ) => <Lines values={ recordTargets( record ) } />,
	},
	{
		key: 'source',
		header: __( 'Source' ),
		className: s.colSource,
		headClassName: s.headCell,
		cellClassName: s.cellText,
		truncate: true,
		render: ( record ) => SOURCE_LABEL[ recordSource( record ) ] ?? NONE,
	},
	{
		key: 'category',
		header: __( 'Category' ),
		className: s.colCategory,
		headClassName: s.headCell,
		cellClassName: s.cellText,
		truncate: true,
		render: ( record ) =>
			CATEGORY_LABEL[ record.category ] ?? ( record.category || NONE ),
	},
];
