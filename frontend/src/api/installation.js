import { http } from './http';

export const getInstallationStatus = () => http.get( '/installation/status' );
