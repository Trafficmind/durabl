import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { RotateCcwIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { NoData } from 'components/NoData';
import { PageCard } from 'components/PageCard';
import { boardStroke } from '../../../lib/iconStroke';
import { SizeBreakdown } from '../SizeBreakdown';
import { useFilesOnDisk } from './hooks/useFilesOnDisk';
import common from '../../common.module.css';
import styles from './styles.module.css';
import { formatSize } from '../../databaseView';

const ICON = 16;

/**
 * Tools → Database's Files on disk (Figma 10462:79468): the install's size on
 * disk, split by section.
 */
export const FilesOnDisk = () => {
	const {
		ready,
		isLoading,
		unavailable,
		stamp,
		total,
		parts,
		recalculating,
		handleRecalculate,
	} = useFilesOnDisk();

	return (
		<PageCard
			title={ __( 'Files on disk' ) }
			subtitle={ __(
				'See how much disk space your site’s files occupy'
			) }
			persistentActions={
				<span className={ common.headActions }>
					{ stamp && (
						<span
							className={ classNames(
								styles.stamp,
								styles.stampHead
							) }
						>
							{ stamp }
						</span>
					) }
					<Button
						variant="secondary"
						icon={
							<RotateCcwIcon
								size={ ICON }
								strokeWidth={ boardStroke( ICON ) }
							/>
						}
						loading={ recalculating }
						onClick={ handleRecalculate }
					>
						{ __( 'Recalculate' ) }
					</Button>
				</span>
			}
			contentClassName={ common.content }
		>
			{ ready ? (
				<>
					<p className={ common.figure }>
						<span className={ common.figureValue }>
							{ formatSize( total ) }
						</span>
						<span className={ common.figureNote }>
							{ __(
								'uncompressed, across your WordPress install'
							) }
						</span>
					</p>
					{ stamp && (
						<span
							className={ classNames(
								styles.stamp,
								styles.stampBody
							) }
						>
							{ stamp }
						</span>
					) }
					<SizeBreakdown
						label={ __( 'Size breakdown' ) }
						total={ total }
						parts={ parts }
					/>
				</>
			) : (
				<NoData
					height={ 160 }
					isLoading={ isLoading }
					unavailable={ unavailable }
				/>
			) }
		</PageCard>
	);
};
