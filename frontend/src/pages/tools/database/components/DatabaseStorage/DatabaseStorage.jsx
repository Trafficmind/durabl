import { __ } from 'lib/i18n';
import { RefreshCwLucideIcon } from 'assets/icons';
import { IconButton } from 'components/IconButton';
import { NoData } from 'components/NoData';
import { PageCard } from 'components/PageCard';
import { boardStroke } from '../../../lib/iconStroke';
import { SizeBreakdown } from '../SizeBreakdown';
import { LargestTables } from './LargestTables';
import { useDatabaseStorage } from './hooks/useDatabaseStorage';
import common from '../../common.module.css';
import styles from './styles.module.css';
import { formatSize } from '../../databaseView';

const ICON = 16;

/**
 * Tools → Database's Database storage (Figma 10462:80423), then the Largest
 * tables card (Figma 10462:80520) that the design puts right under it.
 */
export const DatabaseStorage = () => {
	const {
		ready,
		isLoading,
		unavailable,
		refreshing,
		handleRefresh,
		size,
		tableCount,
		rows,
		engine,
		sources,
	} = useDatabaseStorage();

	return (
		<>
			<PageCard
				title={ __( 'Database storage' ) }
				subtitle={ __(
					'Review WordPress database tables and their storage usage'
				) }
				persistentActions={
					<IconButton
						outlined
						label={ __( 'Refresh' ) }
						disabled={ refreshing }
						onClick={ handleRefresh }
					>
						<RefreshCwLucideIcon
							size={ ICON }
							strokeWidth={ boardStroke( ICON ) }
							className={ refreshing ? styles.spin : undefined }
						/>
					</IconButton>
				}
				contentClassName={ common.content }
			>
				{ ready ? (
					<>
						<div className={ styles.summary }>
							<p className={ common.figure }>
								<span className={ common.figureValue }>
									{ formatSize( size ) }
								</span>
								<span className={ common.figureNote }>
									{ __( 'total database size' ) }
								</span>
							</p>
							<span className={ styles.divider } />
							<span className={ styles.stat }>
								<span className={ styles.statLabel }>
									{ __( 'Tables' ) }
								</span>
								<span className={ styles.statValue }>
									{ tableCount }
								</span>
							</span>
							<span className={ styles.divider } />
							<span className={ styles.stat }>
								<span className={ styles.statLabel }>
									{ __( 'Rows' ) }
								</span>
								<span className={ styles.statValue }>
									{ rows }
								</span>
							</span>
							<span className={ styles.divider } />
							<span className={ styles.stat }>
								<span className={ styles.statLabel }>
									{ __( 'Storage engine' ) }
								</span>
								<span className={ styles.statValue }>
									{ engine }
								</span>
							</span>
						</div>
						<SizeBreakdown
							label={ __( 'Database size by source' ) }
							total={ size }
							parts={ sources }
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
			<LargestTables />
		</>
	);
};
