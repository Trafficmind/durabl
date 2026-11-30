import { __ } from 'lib/i18n';
import { token } from 'lib/colors';
import { NoData } from 'components/NoData';
import { PageCard } from 'components/PageCard';
import { SimpleColumnGraphic } from 'components/graphics/SimpleColumnGraphic';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useVisitorsOnline } from './hooks/useVisitorsOnline';
import styles from './styles.module.css';

export const VisitorsOnline = ( { isInitialized = false } ) => {
	const { onlineNow, bars, pages, isLoading, unavailable } =
		useVisitorsOnline( {
			isInitialized,
		} );

	return (
		<PageCard
			className={ styles.card }
			contentClassName={ styles.body }
			padding="none"
		>
			{ /* Blue header only (Figma): the count over its label, the
			     per-minute bars on the right; the list sits on the card. */ }
			<div className={ styles.header }>
				<div className={ styles.headerText }>
					<span className={ styles.value }>{ onlineNow }</span>
					<span className={ styles.title }>
						{ __( 'Active users' ) }
					</span>
				</div>
				<div className={ styles.bars }>
					<SimpleColumnGraphic
						data={ bars }
						seriesKeys={ [ 'value' ] }
						height={ 49 }
						barSize={ 10 }
						customColor={ token( 'bg-chart-white' ) }
						radius={ [ 2, 2, 2, 2 ] }
						tooltipLabel={ __( 'Requests' ) }
						margin={ { top: 0, right: 0, bottom: 0, left: 0 } }
						emptyLight
					/>
				</div>
			</div>

			<div className={ styles.list }>
				<div className={ styles.listHeader }>
					<span>{ __( 'Most visited pages' ) }</span>
					<span>{ __( 'Views' ) }</span>
				</div>
				<div className={ styles.rows }>
					{ isLoading || pages.length === 0 ? (
						<NoData
							label={ isLoading ? __( 'Loading…' ) : undefined }
							isLoading={ isLoading }
							unavailable={ unavailable }
						/>
					) : (
						pages.map( ( page, i ) => (
							<div key={ i } className={ styles.row }>
								<TruncatedLabel
									bare
									className={ styles.path }
									text={ page.path }
								/>
								<span className={ styles.views }>
									{ page.views }
								</span>
							</div>
						) )
					) }
				</div>
			</div>
		</PageCard>
	);
};
