import { __, _n, sprintf } from 'lib/i18n';
import { formatCount } from 'lib/format';
import { DownloadIcon } from 'assets/icons';
import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { DataTable } from 'components/DataTable';
import { boardStroke } from '../../../../lib/iconStroke';
import { PREVIEW_COLUMNS } from './previewColumns';
import s from './styles.module.css';

// Button icons render at 18px (the shared Button's icon box).
const BUTTON_ICON = 18;

// One sentence, its table count translated with its own plural rules (frontend
// CLAUDE.md → i18n).
const matchesText = ( total, tables ) =>
	sprintf(
		/* translators: 1: number of matches, 2: "N tables". */
		_n( '%1$s match in %2$s', '%1$s matches in %2$s', total ),
		formatCount( total ),
		sprintf(
			/* translators: %d: number of database tables. */
			_n( '%d table', '%d tables', tables ),
			tables
		)
	);

/**
 * The Preview card of Find and replace (Figma 10479:122679): the dry run's
 * match count with a chip per table, the matches with their changed parts
 * marked in DataTable's `framed` box, and the footer that shows every match, downloads the preview and
 * starts the replacement. Pure render — `useFindReplace` owns all of it.
 *
 * @param {Object}   props
 * @param {Object}   props.result         `{ total, tables[], items[], shown }`
 * @param {boolean}  props.showingAll     every match is being paged through
 * @param {boolean}  props.canShowAll     more matches exist than the first ones
 * @param {string}   props.showAllLabel
 * @param {boolean}  props.matchesLoading
 * @param {Function} props.onShowAll
 * @param {?Object}  props.pagination     the pager while every match is shown
 * @param {boolean}  props.exporting
 * @param {Function} props.onExport
 * @param {boolean}  props.canReplace
 * @param {boolean}  props.replacing
 * @param {Function} props.onReplace
 */
export const ReplacePreview = ( {
	result,
	showingAll,
	canShowAll,
	showAllLabel,
	matchesLoading,
	onShowAll,
	pagination,
	exporting,
	onExport,
	canReplace,
	replacing,
	onReplace,
} ) => {
	const found = result.total > 0;

	return (
		<DataTable
			title={ __( 'Preview' ) }
			subtitle={
				<span className={ s.subtitle }>
					{ __(
						'A dry run of the replacement. Review it before anything is written'
					) }
				</span>
			}
			ariaLabel={ __( 'Preview of changes' ) }
			variant="framed"
			toolbar={
				found && (
					<div className={ s.previewHead }>
						<span className={ s.matches }>
							{ matchesText(
								result.total,
								result.tables.length
							) }
						</span>
						<span className={ s.chips }>
							{ result.tables.map( ( table ) => (
								<Badge
									key={ table.name }
									tone={ BadgeTones.SILVER }
								>
									{ table.name } { table.count }
								</Badge>
							) ) }
						</span>
					</div>
				)
			}
			columns={ PREVIEW_COLUMNS }
			rows={ found ? result.items : [] }
			getRowKey={ ( item ) => item.key }
			emptyLabel={ __(
				'Nothing in the selected tables matches this search'
			) }
			emptyHeight={ 120 }
			hideHeadWhenEmpty
			pagination={ pagination }
			footer={
				found && (
					<div className={ s.previewFooter }>
						<span className={ s.shown }>
							{ ! showingAll && (
								<span>
									{ sprintf(
										/* translators: 1: matches shown, 2: all matches. */
										_n(
											'Showing %1$s of %2$s match',
											'Showing %1$s of %2$s matches',
											result.total
										),
										formatCount( result.shown ),
										formatCount( result.total )
									) }
								</span>
							) }
							{ canShowAll && (
								<Button
									variant="link"
									size="sm"
									loading={ matchesLoading }
									onClick={ onShowAll }
								>
									{ showAllLabel }
								</Button>
							) }
						</span>
						<span className={ s.previewActions }>
							<Button
								variant="tertiary"
								icon={
									<DownloadIcon
										width={ BUTTON_ICON }
										height={ BUTTON_ICON }
										strokeWidth={ boardStroke(
											BUTTON_ICON
										) }
									/>
								}
								loading={ exporting }
								onClick={ onExport }
							>
								{ __( 'Download preview (.csv)' ) }
							</Button>
							<Button
								variant="danger"
								loading={ replacing }
								disabled={ ! canReplace }
								onClick={ onReplace }
							>
								{ sprintf(
									/* translators: %s: number of matches. */
									_n(
										'Replace %s match',
										'Replace %s matches',
										result.total
									),
									formatCount( result.total )
								) }
							</Button>
						</span>
					</div>
				)
			}
		/>
	);
};
