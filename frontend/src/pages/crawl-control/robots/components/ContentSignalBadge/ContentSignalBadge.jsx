import { __ } from 'lib/i18n';
import { Badge, BadgeTones } from 'components/Badge';

const ContentSignalBadge = ( { policyEnabled } ) => {
	if ( policyEnabled ) {
		return <Badge tone={ BadgeTones.PINK }>{ __( 'Declared' ) }</Badge>;
	}

	return <Badge tone={ BadgeTones.SILVER }>{ __( 'Not Set' ) }</Badge>;
};

export default ContentSignalBadge;
