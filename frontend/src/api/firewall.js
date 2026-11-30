import { http } from './http';

export const getFirewallStatus = () => http.get( '/firewall/status' );
