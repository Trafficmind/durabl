import { __ } from 'lib/i18n';
import { ActivityIcon, BanIcon, SearchIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { FieldBubble } from 'components/FieldBubble';
import { TextInput } from 'components/TextInput';
import { ToolPanel } from '../../components/ToolPanel';
import { boardStroke } from '../../lib/iconStroke';
import { useWhoisLookupPanel } from './hooks/useWhoisLookupPanel';
import styles from './styles.module.css';
import { PANELS, panelId } from '../panelKeys';

// Looked up, never chosen by a ternary between two `__()` calls.
const RAW_LABEL = {
	show: __( 'Show raw record' ),
	hide: __( 'Hide raw record' ),
};

// The error's bubble over the field, which the field names as its
// description.
const ERROR_ID = 'tm-whois-query-error';

const BLOCK_LABEL = {
	idle: __( 'Block IP' ),
	pending: __( 'Blocking…' ),
};

/**
 * Whois Lookup (Tools design): a floating panel opened from the page header —
 * who holds an address or a domain, and what to do about the address.
 *
 * @param {Object}   props
 * @param {Function} props.onShowInLiveTraffic `( ip ) => void`
 * @param {Object}   props.panel               `ToolPanel` placement props
 */
export const WhoisLookupPanel = ( { onShowInLiveTraffic, panel } ) => {
	const {
		formRef,
		value,
		setValue,
		invalid,
		fieldInvalid,
		looking,
		handleSubmit,
		record,
		showRaw,
		toggleRaw,
		canShowInLiveTraffic,
		handleShowInLiveTraffic,
		canBlockIp,
		blocking,
		handleBlockIp,
	} = useWhoisLookupPanel( { onShowInLiveTraffic } );

	return (
		<ToolPanel
			id={ panelId( PANELS.WHOIS ) }
			title={ __( 'Whois Lookup' ) }
			{ ...panel }
		>
			<form
				ref={ formRef }
				className={ styles.query }
				onSubmit={ handleSubmit }
			>
				<div className={ styles.input }>
					<span className={ styles.searchIcon } aria-hidden="true">
						<SearchIcon
							width={ 20 }
							height={ 20 }
							strokeWidth={ boardStroke( 20 ) }
						/>
					</span>
					<TextInput
						size="lg"
						value={ value }
						onChange={ setValue }
						placeholder={ __( 'Enter IP' ) }
						ariaLabel={ __( 'IP address or domain' ) }
						ariaDescribedBy={ invalid ? ERROR_ID : undefined }
						invalid={ fieldInvalid }
					/>
					{ invalid && (
						// Over the field: with no record under it, the form
						// ends the panel, which scrolls and keeps its height.
						<FieldBubble id={ ERROR_ID } above>
							{ __( 'Enter an IP address or a domain name' ) }
						</FieldBubble>
					) }
				</div>
				<Button type="submit" size="lg" loading={ looking }>
					{ __( 'Look up' ) }
				</Button>
			</form>

			{ record && (
				<>
					<div className={ styles.result }>
						<div className={ styles.holder }>
							<span className={ styles.holderName }>
								{ record.holder }
							</span>
							<span className={ styles.holderMeta }>
								{ record.meta }
							</span>
						</div>
						<dl className={ styles.fields }>
							{ record.fields.map( ( field ) => (
								<div
									key={ field.key }
									className={ styles.field }
								>
									<dt>{ field.label }</dt>
									<dd>{ field.text }</dd>
								</div>
							) ) }
						</dl>
						{ showRaw && (
							<pre className={ styles.raw }>{ record.raw }</pre>
						) }
					</div>

					<div className={ styles.footer }>
						<button
							type="button"
							className={ styles.rawToggle }
							aria-expanded={ showRaw }
							onClick={ toggleRaw }
						>
							{ RAW_LABEL[ showRaw ? 'hide' : 'show' ] }
						</button>
						<div className={ styles.actions }>
							{ canShowInLiveTraffic && (
								<Button
									variant="secondary"
									size="lg"
									icon={
										<ActivityIcon
											size={ 20 }
											strokeWidth={ boardStroke( 20 ) }
										/>
									}
									onClick={ handleShowInLiveTraffic }
									className={ styles.grow }
								>
									{ __( 'Show in Live Traffic' ) }
								</Button>
							) }
							{ canBlockIp && (
								<Button
									variant="critical"
									size="lg"
									icon={
										<BanIcon
											size={ 20 }
											strokeWidth={ boardStroke( 20 ) }
										/>
									}
									onClick={ handleBlockIp }
									disabled={ blocking }
								>
									{
										BLOCK_LABEL[
											blocking ? 'pending' : 'idle'
										]
									}
								</Button>
							) }
						</div>
					</div>
				</>
			) }
		</ToolPanel>
	);
};
