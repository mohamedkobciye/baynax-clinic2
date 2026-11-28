BAYNAX CLINIC - Outpatient Clinic System
========================================

This is the CLINIC (outpatient only) edition. There are no admissions,
wards, beds or nurse role - a patient is registered, checked in, pays the
consultation fee, sees the doctor, does tests and collects medicine, and
goes home the same day.

SETUP (XAMPP)
1. Put this folder in htdocs as  C:\xampp\htdocs\baynax-clinic
   (keep index.php, hms\ and assets\ side by side).
2. Open phpMyAdmin -> Import -> choose  _db\baynax_clinic_database.sql -> Go.
   It creates the database "baynax_clinic" with:
     - 6 clinic departments (General Medicine (OPD), Pediatrics,
       Obstetrics & Gynecology, Laboratory, Radiology & Imaging, Pharmacy)
     - 213 lab tests + result templates, 136 medicines (stock 0),
       roles and permissions
     - NO patients, staff or doctors - it is a clean start.
3. Copy hms\include\config.local.sample.php to hms\include\config.local.php
   and set the database settings (DB_NAME 'baynax_clinic').
4. Open  http://localhost/baynax-clinic/          (public website)
         http://localhost/baynax-clinic/hms/login.php  (staff login)

FIRST LOGIN
   Username: admin
   Password: Baynax@2026      <- change it at once (Change Password)
Then add departments/staff/doctors from the admin menu.

ROLES IN THE CLINIC
   Administrator / Manager, Doctor, Receptionist, Laboratory Technician,
   Pharmacy. (The Nurse role is switched off - it only works the wards.)

THE PATIENT'S JOURNEY
   Reception: register -> check-in (vitals) -> consultation fee paid
   Doctor:    Outpatient Form -> Investigations -> Consultation ->
              Prescription -> decision: Patient Out / Refer / Follow-up
   Reception: prices and takes payment for investigations
   Laboratory: collect -> process -> result -> release to the doctor
   Pharmacy:  bills the prescription, takes payment, dispenses

EDITION SWITCH
   hms\include\brand.php has  define('HMS_EDITION', 'clinic');
   Set it to 'hospital' to turn the inpatient side (admissions, wards,
   beds, nursing) back on - the same code runs both editions.

BRANDING
   Name, slogan, phone, email, address, opening hours and theme colours:
       hms\include\brand.php
   Website "About" and "Contact" text: Admin -> Pages (About Us / Contact Us).
   Logos: assets\images\baynax-logo.png, baynax-logo-full.png,
          baynax-logo-full-light.png  (same files in hms\assets\images).
   Website photo gallery: put your own .jpg/.png photos in
          assets\images\baynax-gallery\  - the gallery appears automatically.
