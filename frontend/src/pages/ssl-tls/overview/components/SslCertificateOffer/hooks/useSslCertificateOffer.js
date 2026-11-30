import { __ } from 'lib/i18n';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { domainBindingFrom } from 'lib/domainBinding';
import { DomainAssignmentStatus } from 'lib/domainAssignmentStatus';
import { domainLinkHref } from 'components/DomainLinkNotice';

const PASSIVE = { enabled: false };

const STEP_LABELS = {
	connect: __( 'Connect account' ),
	link: __( 'Link domain' ),
	route: __( 'Route traffic through Trafficmind' ),
};

export const useSslCertificateOffer = () => {
	const { data: status } = useInstallationStatusQuery( PASSIVE );

	if ( ! status ) {
		return { visible: false, steps: [], action: null };
	}

	const settingsHref = window.durabl?.adminUrls?.settings || null;
	const domainHref = domainLinkHref();
	const done = {
		connect: true === status.connected,
		link: domainBindingFrom( status ).zoneBound,
		route:
			DomainAssignmentStatus.ASSIGNED === status.domain_assignment_status,
	};
	const hrefs = {
		connect: settingsHref,
		link: domainHref,
		route: domainHref,
	};
	const currentKey = Object.keys( done ).find( ( key ) => ! done[ key ] );

	return {
		visible: Boolean( currentKey ),
		steps: Object.keys( done ).map( ( key, index ) => ( {
			key,
			number: index + 1,
			label: STEP_LABELS[ key ],
			done: done[ key ],
			current: key === currentKey,
		} ) ),
		action:
			currentKey && hrefs[ currentKey ]
				? {
						label: STEP_LABELS[ currentKey ],
						href: hrefs[ currentKey ],
				  }
				: null,
	};
};
