<?php
/*
 |--------------------------------------------------------------------------
 | Baynax Clinic - brand settings
 |--------------------------------------------------------------------------
 | Change the clinic's name, slogan, contact details and theme colours
 | here - every page, print-out and the public website read from this file.
 | Logos live in /assets/images (baynax-logo.png = square mark,
 | baynax-logo-full.png = mark + name, baynax-logo-full-light.png = white
 | version for dark backgrounds).
 */

/*
 | Which product this copy is. The same code runs both editions:
 |   'hospital' - full hospital: outpatient + inpatient (wards, beds, nursing)
 |   'clinic'   - outpatient clinic: no admissions, wards, beds or nurse role
 | Switching an existing hospital database to 'clinic' only hides inpatient
 | screens; nothing is deleted.
 */
if (!defined('HMS_EDITION')) {
    define('HMS_EDITION', 'clinic');
}

if (!defined('HMS_BRAND_NAME')) {
    define('HMS_BRAND_NAME', 'Baynax Clinic');
    define('HMS_BRAND_SHORT', 'BAYNAX');
    define('HMS_BRAND_TAGLINE', 'Outpatient Clinic');
    define('HMS_BRAND_SLOGAN', 'See the Doctor · Get Tested · Collect Your Medicine');

    /* Public contact details (used on the website when the admin has not
       filled in "Contact Us" under Pages). Edit to the real details. */
    define('HMS_BRAND_PHONE', '+252 63 0000000');
    define('HMS_BRAND_EMAIL', 'info@baynaxclinic.com');
    define('HMS_BRAND_ADDRESS', 'Main Road, Hargeisa, Somaliland');
    define('HMS_BRAND_HOURS', 'Clinic: Sat – Thu 7:00 AM – 9:00 PM · Pharmacy: 7:00 AM – 10:00 PM');

    /* Theme colours */
    define('HMS_BRAND_PRIMARY', '#0f8a7e');      // teal - buttons, links, active menu
    define('HMS_BRAND_PRIMARY_DARK', '#0b6f66');
    define('HMS_BRAND_DEEP', '#053b3a');         // sidebar / headings
    define('HMS_BRAND_ACCENT', '#22c55e');       // pharmacy green
    define('HMS_BRAND_SOFT', '#ecf8f4');
}

/**
 * Bootstrap's built-in "primary" is blue. This re-colours every primary
 * button, badge, link, pagination, focus ring and checkbox to the Baynax
 * palette, so no page has to be edited one by one.
 */
function hms_brand_css()
{
    $p = HMS_BRAND_PRIMARY;
    $pd = HMS_BRAND_PRIMARY_DARK;
    $deep = HMS_BRAND_DEEP;
    return '<style id="baynax-brand">
:root{--bs-primary:' . $p . ';--bs-primary-rgb:15,138,126;--bs-link-color:' . $p . ';--bs-link-color-rgb:15,138,126;--bs-link-hover-color:' . $pd . ';--bs-link-hover-color-rgb:11,111,102;--bs-primary-text-emphasis:' . $deep . ';--bs-primary-bg-subtle:#d7f0e8;--bs-primary-border-subtle:#a7dccd;--bs-focus-ring-color:rgba(15,138,126,.25);--brand-accent:' . HMS_BRAND_ACCENT . ';}
.btn-primary{--bs-btn-bg:' . $p . ';--bs-btn-border-color:' . $p . ';--bs-btn-hover-bg:' . $pd . ';--bs-btn-hover-border-color:' . $pd . ';--bs-btn-active-bg:#095c55;--bs-btn-active-border-color:#095c55;--bs-btn-disabled-bg:' . $p . ';--bs-btn-disabled-border-color:' . $p . ';--bs-btn-focus-shadow-rgb:15,138,126;}
.btn-outline-primary{--bs-btn-color:' . $p . ';--bs-btn-border-color:' . $p . ';--bs-btn-hover-bg:' . $p . ';--bs-btn-hover-border-color:' . $p . ';--bs-btn-active-bg:' . $pd . ';--bs-btn-active-border-color:' . $pd . ';--bs-btn-disabled-color:' . $p . ';--bs-btn-disabled-border-color:' . $p . ';--bs-btn-focus-shadow-rgb:15,138,126;}
.text-primary{color:' . $p . '!important}.bg-primary,.text-bg-primary{background-color:' . $p . '!important;color:#fff!important}.border-primary{border-color:' . $p . '!important}
.link-primary{color:' . $p . '!important}.form-control:focus,.form-select:focus{border-color:#6cc5b6;box-shadow:0 0 0 .25rem rgba(15,138,126,.18)}
.form-check-input:checked{background-color:' . $p . ';border-color:' . $p . '}.form-check-input:focus{border-color:#6cc5b6;box-shadow:0 0 0 .25rem rgba(15,138,126,.18)}
.nav-pills .nav-link.active,.nav-pills .show>.nav-link{background-color:' . $p . '}.nav-tabs .nav-link.active{color:' . $deep . ';border-top:3px solid ' . $p . '}
.page-link{color:' . $p . '}.active>.page-link,.page-link.active{background-color:' . $p . ';border-color:' . $p . '}
.list-group-item.active{background-color:' . $p . ';border-color:' . $p . '}.progress-bar{background-color:' . $p . '}
.dropdown-item.active,.dropdown-item:active{background-color:' . $p . '}.accordion-button:not(.collapsed){color:' . $deep . ';background-color:#e3f5ef}
</style>';
}
