import { __, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { Badge } from 'components/Badge';
import { IconButton } from 'components/IconButton';
import { Trash2Icon } from 'assets/icons';
import { STATUS_LABELS } from '../constants';
import { STATUS_VARIANT_CLASS } from './cells';
import styles from '../performance.module.css';

export const makeTrackedColumns = ( { canManage, busy, remove } ) => [
	{
		key: 'url',
		header: __( 'URL' ),
		className: styles.colTracked,
		render: ( item ) => (
			<span className={ styles.trackedUrl }>{ item.url }</span>
		),
	},
	{
		key: 'last_score',
		header: __( 'Score' ),
		className: styles.colTracked,
		render: ( item ) => item.last_score ?? '—',
	},
	{
		key: 'last_status',
		header: __( 'Status' ),
		className: styles.colTracked,
		render: ( item ) =>
			STATUS_LABELS[ item.last_status ] ? (
				<Badge className={ STATUS_VARIANT_CLASS[ item.last_status ] }>
					{ STATUS_LABELS[ item.last_status ] }
				</Badge>
			) : (
				'—'
			),
	},
	{
		key: 'next_run_at',
		header: __( 'Next run' ),
		className: styles.colTracked,
		render: ( item ) => formatDateTimeStamp( item.next_run_at ),
	},
	...( canManage
		? [
				{
					key: 'remove',
					header: __( 'Actions' ),
					className: styles.colRemove,
					render: ( item ) =>
						item.removable ? (
							<IconButton
								className={ styles.removeButton }
								disabled={ busy }
								onClick={ () => remove( item.id ) }
								label={ sprintf(
									/* translators: %s: the tracked URL. */
									__( 'Remove %s from tracking' ),
									item.url
								) }
							>
								<Trash2Icon size={ 20 } strokeWidth={ 1.3 } />
							</IconButton>
						) : (
							'—'
						),
				},
		  ]
		: [] ),
];
