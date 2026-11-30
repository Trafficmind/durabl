import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { NoData } from 'components/NoData';
import { formatNumberShort } from 'lib/utils';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useTlsTrafficAnalytics } from './hooks/useTlsTrafficAnalytics';

import styles from './tls-traffic-analytics.module.css';

const TONES = [ styles.critical, styles.accent, styles.success ];

const toneFor = ( index ) => TONES[ index % TONES.length ];

// With no traffic to count, every row says so: the legend counts requests and
// does not know the encryption mode, so it never calls one of them current.
const DEFAULT_TLS_LEGEND = [
	{ name: __( 'Off (not secure)' ), value: __( 'No data' ) },
	{ name: __( 'TLS 1.2' ), value: __( 'No data' ) },
	{ name: __( 'TLS 1.3' ), value: __( 'No data' ) },
];

const LegendRow = ( { name, index, value, muted } ) => (
	<div className={ styles.legendItem }>
		<span className={ styles.legendLabel }>
			<span className={ classNames( styles.dot, toneFor( index ) ) } />
			<TruncatedLabel
				bare
				className={ styles.legendName }
				text={ name }
			/>
		</span>
		<span
			className={ classNames(
				styles.legendValue,
				muted && styles.legendValueMuted
			) }
		>
			{ value }
		</span>
	</div>
);

const TlsTrafficAnalytics = () => {
	const { unavailable, loading, hasData, sortedData, barLabel } =
		useTlsTrafficAnalytics();

	return (
		<div className={ styles.section }>
			<div className={ styles.head }>
				<span className={ styles.title }>
					{ __( 'SSL-encrypted traffic' ) }
				</span>
				<span className={ styles.period }>
					{ __( 'Last 24 hours' ) }
				</span>
			</div>
			{ hasData ? (
				<div
					className={ styles.bar }
					role="img"
					aria-label={ barLabel }
				>
					{ sortedData.map( ( item, index ) => (
						<span
							key={ item.name }
							className={ classNames(
								styles.segment,
								toneFor( index )
							) }
							style={ { flexBasis: `${ item.share }%` } }
							title={ `${ item.name }: ${ formatNumberShort(
								item.total_requests
							) }` }
						/>
					) ) }
				</div>
			) : (
				<div
					className={ classNames(
						styles.bar,
						loading && styles.barLoading
					) }
				/>
			) }
			{ unavailable && (
				<NoData
					unavailable
					height={ 72 }
					unavailableText={ __(
						'TLS traffic statistics are currently unavailable for this domain'
					) }
				/>
			) }
			{ ! unavailable && (
				<div className={ styles.legend }>
					{ hasData
						? sortedData.map( ( item, index ) => (
								<LegendRow
									key={ item.name }
									name={ item.name }
									index={ index }
									value={ formatNumberShort(
										item.total_requests
									) }
								/>
						  ) )
						: DEFAULT_TLS_LEGEND.map( ( item, index ) => (
								<LegendRow
									key={ item.name }
									name={ item.name }
									index={ index }
									value={ item.value }
									muted
								/>
						  ) ) }
				</div>
			) }
		</div>
	);
};

export default TlsTrafficAnalytics;
