export type PortalLocale = 'ru' | 'en';

export type PortalUrls = {
    home: string;
    services: string;
    specialists: string;
    bookings: string;
    health: string;
    more: string;
    profile: string;
    medicalProfile: string;
    communities: string;
    finance: string;
    giftCertificates: string;
    surveys: string;
    companion: string;
    tracker: string;
    referrals: string;
    feedback: string;
    attribution: string;
    booking: string;
    b2b: string;
};

export type PortalShell = {
    authenticated: boolean;
    clientName: string | null;
    confirmedFirstName?: string | null;
    availableBonus?: string | null;
    bonusCurrencyUnavailable?: boolean;
    isPartner: boolean;
    locale: PortalLocale;
    timezone?: string;
    localeUrl: string;
    urls: PortalUrls;
};

export type PortalNavKey = 'home' | 'bookings' | 'health' | 'companion' | 'more' | null;

export type PortalIconName =
    | 'home'
    | 'calendar'
    | 'check'
    | 'sparkles'
    | 'wallet'
    | 'user'
    | 'phone'
    | 'mail'
    | 'telegram'
    | 'paperclip'
    | 'info'
    | 'refresh'
    | 'health'
    | 'more'
    | 'arrow'
    | 'close'
    | 'plus'
    | 'external-link'
    | 'download'
    | 'map'
    | 'pin'
    | 'compass'
    | 'globe';
