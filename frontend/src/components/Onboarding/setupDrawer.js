// Whether the setup drawer is open. Module state rather than a component's, so
// the Dashboard's "Setup checklist" button opens the one drawer the page shell
// mounts (`OnboardingSetup`, from `lib/mountApp`'s `wrap()`).
let open = false;
const listeners = new Set();

const set = ( next ) => {
	if ( next === open ) {
		return;
	}
	open = next;
	listeners.forEach( ( listener ) => listener() );
};

export const openSetupDrawer = () => set( true );
export const closeSetupDrawer = () => set( false );
export const isSetupDrawerOpen = () => open;
export const subscribeSetupDrawer = ( listener ) => {
	listeners.add( listener );
	return () => listeners.delete( listener );
};
