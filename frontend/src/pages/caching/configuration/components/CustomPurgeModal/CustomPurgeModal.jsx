import { __ } from 'lib/i18n';
import { PageModal } from 'components/PageModal';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { TextArea } from 'components/TextArea';
import { useCustomPurgeModal } from './hooks/useCustomPurgeModal';
import s from './styles.module.css';

const TABS = [
	{ key: 'url', label: __( 'URL' ) },
	{ key: 'hostname', label: __( 'Hostname' ) },
	{ key: 'prefix', label: __( 'Prefix' ) },
];

const placeholderFor = ( tab, domainName ) => {
	if ( tab === 'hostname' ) {
		return `www.${ domainName }\nblog.${ domainName }`;
	}
	if ( tab === 'prefix' ) {
		return `www.${ domainName }/foo`;
	}
	return `https://www.${ domainName }\nhttps://www.${ domainName }/cat.jpg`;
};

const CustomPurgeModal = ( { show, onHide, onPurge } ) => {
	const {
		domainName,
		refs,
		errors,
		activeTab,
		setActiveTab,
		purgeValues,
		handleValueChange,
		handlePurge,
	} = useCustomPurgeModal( { show, onPurge, onHide } );

	return (
		<PageModal
			open={ show }
			onClose={ onHide }
			title={ __( 'Custom purge' ) }
			submitLabel={ __( 'Purge' ) }
			onSubmit={ handlePurge }
			width="min( 460px, calc( 100vw - 32px ) )"
			className={ s.dialog }
		>
			{ /* Row wrapper: the dialog column stretches children, the
			     fit-sized track should hug its tabs instead. */ }
			<div className={ s.tabsRow }>
				<SegmentedTabs
					fit
					tabs={ TABS }
					activeKey={ activeTab }
					onSelect={ setActiveTab }
					label={ __( 'Purge by' ) }
				/>
			</div>

			<TextArea
				key={ activeTab }
				ref={ refs[ activeTab ] }
				rows={ 5 }
				invalid={ errors[ activeTab ] }
				ariaLabel={ __( 'Purge by' ) }
				placeholder={ placeholderFor( activeTab, domainName ) }
				value={ purgeValues[ activeTab ] }
				onChange={ ( value ) => handleValueChange( activeTab, value ) }
			/>
		</PageModal>
	);
};

export default CustomPurgeModal;
