<?php
session_start();
include_once 'hms/include/config.php';

/* ---------------------------------------------------------------------
 | Contact form
 * ------------------------------------------------------------------- */
if (isset($_POST['submit'])) {
    hms_verify_csrf();
    $name = hms_post('fullname');
    $email = hms_post('emailid');
    $mobile = hms_post('mobileno');
    $message = hms_post('description');

    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^[0-9+\-\s]{7,20}$/', $mobile) || $message === '') {
        hms_flash('danger', 'Please enter valid contact details.');
    } else {
        hms_execute(
            $con,
            'INSERT INTO tblcontactus(fullname, email, contactno, message) VALUES(?, ?, ?, ?)',
            'ssss',
            array($name, $email, $mobile, $message)
        );
        $queryId = mysqli_insert_id($con);
        hms_notify($con, 'admin', null, 'New contact query', $name . ' submitted a contact query.');
        hms_log_audit($con, 'public', 0, 'contact_query_created', 'tblcontactus', $queryId, 'New public contact query.');
        hms_flash('success', 'Thank you. Your message has been sent - our team will contact you soon.');
        hms_redirect('index.php#contact');
    }
}

$flash = hms_get_flash();

/* About / contact text comes from Admin > Pages; the brand file is the fallback. */
$about = hms_fetch_one($con, "SELECT * FROM tblpage WHERE PageType = 'aboutus'");
$contact = hms_fetch_one($con, "SELECT * FROM tblpage WHERE PageType = 'contactus'");
$phone = trim((string) ($contact['MobileNumber'] ?? '')) ?: HMS_BRAND_PHONE;
$email = trim((string) ($contact['Email'] ?? '')) ?: HMS_BRAND_EMAIL;
$address = trim(strip_tags((string) ($contact['PageDescription'] ?? ''))) ?: HMS_BRAND_ADDRESS;
$aboutText = trim(strip_tags((string) ($about['PageDescription'] ?? '')));

/* Live figures from the system itself */
function baynax_count($con, $sql)
{
    $row = hms_fetch_one($con, $sql);
    return $row ? (int) array_values($row)[0] : 0;
}
$doctors = hms_table_exists($con, 'doctors') ? hms_active_doctors($con) : array();
$doctors = is_array($doctors) ? $doctors : array();
$stats = array(
    'doctors' => count($doctors),
    'departments' => hms_table_exists($con, 'departments') ? baynax_count($con, 'SELECT COUNT(*) FROM departments') : 0,
    'medicines' => hms_table_exists($con, 'medicines') ? baynax_count($con, "SELECT COUNT(*) FROM medicines WHERE status = 'Active' OR status IS NULL") : 0,
    'tests' => hms_table_exists($con, 'lab_tests') ? baynax_count($con, 'SELECT COUNT(*) FROM lab_tests') : 0,
);

$services = array(
    array('bi-person-vcard', 'General Consultation', 'See a general doctor for fever, pain, infections and everyday illness - registration, vitals and consultation in one visit.'),
    array('bi-heart-pulse', 'Specialist Clinics', 'Book with our specialists for ongoing care of chronic conditions such as diabetes and blood pressure.'),
    array('bi-gender-female', 'Mother & Child', 'Antenatal check-ups, family planning, child check-ups and vaccinations.'),
    array('bi-droplet-half', 'Laboratory', 'Blood, urine and stool tests, chemistry and kidney function - results sent straight to your doctor.'),
    array('bi-activity', 'Diagnostics', 'Ultrasound, ECG and other tests ordered by your doctor, paid for and reported in the same visit.'),
    array('bi-bandaid', 'Minor Procedures', 'Wound dressing, injections, stitches and other small procedures done in the clinic.'),
    array('bi-calendar-check', 'Follow-up Care', 'Your doctor sets your return date and your whole history is ready when you come back.'),
    array('bi-capsule', 'Pharmacy', 'A pharmacy inside the clinic - your prescription is ready when you leave the doctor.'),
);

$pharmacyPoints = array(
    array('bi-prescription2', 'Prescription dispensing', 'Prescriptions from our doctors reach the pharmacy instantly - no lost papers.'),
    array('bi-bag-plus', 'Everyday medicines', 'Pain relief, antibiotics on prescription, vitamins, baby care and first-aid supplies.'),
    array('bi-chat-heart', 'Medicine counselling', 'Our pharmacists explain how and when to take every medicine.'),
    array('bi-tags', 'Fair, clear prices', 'Every item is billed from one price list with a printed receipt.'),
);

/* Photos: drop pictures into assets/images/baynax-gallery and they appear here. */
$galleryImages = array();
$galleryDir = __DIR__ . '/assets/images/baynax-gallery';
if (is_dir($galleryDir)) {
    $found = glob($galleryDir . '/*.{jpg,jpeg,png,JPG,JPEG,PNG,webp}', GLOB_BRACE);
    foreach ((array) $found as $path) {
        if (is_file($path)) {
            $galleryImages[] = basename($path);
        }
    }
    sort($galleryImages);
}

function baynax_initials($name)
{
    $name = trim(preg_replace('/^(dr|drs|dr\.)\s+/i', '', (string) $name));
    $parts = preg_split('/\s+/', $name);
    $out = '';
    foreach (array_slice($parts, 0, 2) as $p) {
        $out .= strtoupper(substr($p, 0, 1));
    }
    return $out !== '' ? $out : 'DR';
}
$brandName = HMS_BRAND_NAME;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="<?php echo hms_e($brandName); ?> - outpatient consultations, specialist clinics, laboratory and a pharmacy under one roof.">
    <title><?php echo hms_e($brandName); ?> | <?php echo hms_e(HMS_BRAND_SLOGAN); ?></title>
    <link rel="icon" type="image/png" href="assets/images/favicon.png?v=3">
    <link rel="apple-touch-icon" href="assets/images/baynax-logo.png?v=3">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo hms_brand_css(); ?>
    <style>
        :root { --teal:#0f8a7e; --teal-dark:#0b6f66; --deep:#053b3a; --green:#22c55e; --mint:#ecf8f4; --ink:#10302e; --muted:#5b6b69; }
        body { font-family: Inter, system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background:#fff; }
        a { text-decoration:none; }
        .topstrip { background: var(--deep); color:#cdeee5; font-size:13px; }
        .topstrip i { color: var(--green); }
        .navbar { box-shadow: 0 6px 24px rgba(5,59,58,.08); }
        .navbar-brand img { height:48px; }
        .nav-link { font-weight:600; color: var(--ink) !important; }
        .nav-link:hover { color: var(--teal) !important; }
        .btn-brand { background: var(--teal); color:#fff; border:0; font-weight:700; }
        .btn-brand:hover { background: var(--teal-dark); color:#fff; }
        .btn-green { background: var(--green); color:#053b1f; border:0; font-weight:700; }
        .btn-green:hover { background:#16a34a; color:#fff; }
        .hero { position:relative; color:#fff; background: url('assets/images/baynax-hero.jpg') center/cover no-repeat; overflow:hidden; }
        .hero:after { content:""; position:absolute; inset:0; background: linear-gradient(90deg, rgba(5,59,58,.92) 0%, rgba(5,59,58,.55) 60%, rgba(5,59,58,.25) 100%); }
        .hero .container { position:relative; z-index:1; }
        .hero h1 { font-weight:800; font-size: clamp(34px, 5vw, 58px); line-height:1.08; }
        .hero .lead { color:#d7f0e8; max-width:560px; }
        .eyebrow { display:inline-flex; align-items:center; gap:8px; font-size:12px; font-weight:800; letter-spacing:.16em; text-transform:uppercase; color: var(--teal); }
        .hero .eyebrow { color:#86efac; }
        .hero-card { background: rgba(255,255,255,.96); color: var(--ink); border-radius: 22px; padding: 24px; box-shadow: 0 30px 70px rgba(0,0,0,.25); }
        .hero-card .row-item { display:flex; gap:14px; align-items:center; padding:12px 0; border-bottom:1px dashed #d3ebe4; }
        .hero-card .row-item:last-child { border-bottom:0; }
        .icon-bubble { width:48px; height:48px; flex:0 0 48px; border-radius:14px; display:inline-flex; align-items:center; justify-content:center; background: var(--mint); color: var(--teal); font-size:22px; }
        .icon-bubble.green { background:#dcfce7; color:#15803d; }
        .icon-bubble.red { background:#fee2e2; color:#dc2626; }
        .stats { margin-top:-46px; position:relative; z-index:2; }
        .stat-box { background:#fff; border-radius:18px; padding:20px; box-shadow: 0 18px 44px rgba(5,59,58,.12); border:1px solid #e3f1ec; }
        .stat-box strong { font-size:30px; color: var(--deep); display:block; line-height:1; }
        .stat-box span { color: var(--muted); font-size:14px; }
        section { padding: 84px 0; }
        .section-title h2 { font-weight:800; color: var(--deep); font-size: clamp(28px,3.5vw,40px); }
        .section-title p { color: var(--muted); max-width:640px; }
        .service-card { height:100%; background:#fff; border:1px solid #e3f1ec; border-radius:18px; padding:24px; transition:.2s; }
        .service-card:hover { transform: translateY(-4px); box-shadow: 0 18px 40px rgba(5,59,58,.10); border-color:#bfe5da; }
        .service-card h3 { font-size:18px; font-weight:800; margin:16px 0 8px; color: var(--deep); }
        .service-card p { color: var(--muted); font-size:14px; margin:0; }
        .service-card.pharmacy { background: linear-gradient(135deg,#053b3a,#0f8a7e); color:#fff; border:0; }
        .service-card.pharmacy h3 { color:#fff; } .service-card.pharmacy p { color:#d7f0e8; }
        .service-card.pharmacy .icon-bubble { background: rgba(255,255,255,.15); color:#86efac; }
        .pharmacy-band { background: linear-gradient(135deg, #ecf8f4 0%, #f5fcf9 100%); }
        .pharmacy-visual { background: linear-gradient(135deg,#053b3a,#0f8a7e); border-radius: 28px; color:#fff; padding: 34px; position:relative; overflow:hidden; }
        .pharmacy-visual:before { content:""; position:absolute; right:-60px; top:-60px; width:240px; height:240px; border-radius:50%; background: rgba(134,239,172,.15); }
        .pharmacy-visual .big-icon { font-size:64px; color:#86efac; }
        .hours { background: rgba(255,255,255,.1); border:1px solid rgba(255,255,255,.18); border-radius:14px; padding:14px 16px; }
        .point { display:flex; gap:14px; margin-bottom:22px; }
        .point h4 { font-size:17px; font-weight:800; margin:0 0 4px; color: var(--deep); }
        .point p { color: var(--muted); margin:0; font-size:14px; }
        .doctor-card { background:#fff; border:1px solid #e3f1ec; border-radius:18px; padding:24px 18px; text-align:center; height:100%; }
        .doctor-avatar { width:84px; height:84px; border-radius:50%; margin:0 auto 14px; display:flex; align-items:center; justify-content:center; font-weight:800; font-size:26px; color:#fff; background: linear-gradient(135deg,#0f8a7e,#22c55e); box-shadow: 0 12px 26px rgba(15,138,126,.3); }
        .doctor-card h5 { font-weight:800; color: var(--deep); margin-bottom:4px; }
        .doctor-card small { color: var(--teal); font-weight:700; }
        .steps { counter-reset: step; }
        .step { position:relative; background:#fff; border-radius:18px; padding:26px 22px 22px; border:1px solid #e3f1ec; height:100%; }
        .step:before { counter-increment: step; content: counter(step); position:absolute; top:-18px; left:22px; width:38px; height:38px; border-radius:12px; background: var(--teal); color:#fff; font-weight:800; display:flex; align-items:center; justify-content:center; box-shadow: 0 10px 20px rgba(15,138,126,.3); }
        .step h5 { font-weight:800; color: var(--deep); margin-top:8px; }
        .step p { color: var(--muted); font-size:14px; margin:0; }
        .bg-mint { background: var(--mint); }
        .gallery-img { width:100%; height:240px; object-fit:cover; border-radius:16px; }
        .cta { background: linear-gradient(135deg,#053b3a,#0f8a7e); color:#fff; border-radius: 26px; padding: 40px; }
        .contact-card { background:#fff; border:1px solid #e3f1ec; border-radius:18px; padding:22px; height:100%; }
        .form-control { border-radius:12px; padding:12px 14px; }
        footer { background: #042b2a; color:#a9cfc6; }
        footer h6 { color:#fff; font-weight:800; }
        footer a { color:#a9cfc6; } footer a:hover { color:#fff; }
        .floating-call { position:fixed; right:18px; bottom:18px; z-index:30; }
        @media (max-width: 991.98px) { section { padding: 60px 0; } .stats { margin-top: 24px; } }
    </style>
</head>
<body>

<div class="topstrip py-2 d-none d-md-block">
    <div class="container d-flex justify-content-between">
        <div><i class="bi bi-clock me-1"></i> <?php echo hms_e(HMS_BRAND_HOURS); ?></div>
        <div class="d-flex gap-4">
            <span><i class="bi bi-telephone me-1"></i> <?php echo hms_e($phone); ?></span>
            <span><i class="bi bi-envelope me-1"></i> <?php echo hms_e($email); ?></span>
        </div>
    </div>
</div>

<nav class="navbar navbar-expand-lg bg-white sticky-top py-2">
    <div class="container">
        <a class="navbar-brand" href="index.php"><img src="assets/images/baynax-logo-full.png?v=3" alt="<?php echo hms_e($brandName); ?>"></a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav" aria-label="Menu"><span class="navbar-toggler-icon"></span></button>
        <div class="collapse navbar-collapse" id="mainNav">
            <ul class="navbar-nav ms-auto align-items-lg-center gap-lg-2">
                <li class="nav-item"><a class="nav-link" href="#services">Services</a></li>
                <li class="nav-item"><a class="nav-link" href="#pharmacy">Pharmacy</a></li>
                <li class="nav-item"><a class="nav-link" href="#doctors">Doctors</a></li>
                <li class="nav-item"><a class="nav-link" href="#visit">Your Visit</a></li>
                <li class="nav-item"><a class="nav-link" href="#contact">Contact</a></li>
                <li class="nav-item ms-lg-2 mt-2 mt-lg-0"><a class="btn btn-brand rounded-pill px-4" href="hms/login.php"><i class="bi bi-box-arrow-in-right me-1"></i> Staff Login</a></li>
            </ul>
        </div>
    </div>
</nav>

<?php if ($flash) { $type = $flash['type'] === 'error' ? 'danger' : $flash['type']; ?>
    <div class="container mt-3"><div class="alert alert-<?php echo hms_e($type); ?> alert-dismissible fade show"><?php echo hms_e($flash['message']); ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div></div>
<?php } ?>

<header class="hero">
    <div class="container py-5">
        <div class="row align-items-center g-5 py-lg-5">
            <div class="col-lg-7 pb-5">
                <div class="eyebrow mb-3"><i class="bi bi-plus-circle-fill"></i> <?php echo hms_e(HMS_BRAND_SLOGAN); ?></div>
                <h1>Your doctor, your lab and your pharmacy, in one visit.</h1>
                <p class="lead mt-4">At <?php echo hms_e($brandName); ?> you see the doctor, get your tests done and collect your medicines in one visit - no long queues, no lost papers.</p>
                <div class="d-flex flex-wrap gap-3 mt-4">
                    <a class="btn btn-green btn-lg rounded-pill px-4" href="tel:<?php echo hms_e(preg_replace('/[^0-9+]/', '', $phone)); ?>"><i class="bi bi-telephone-fill me-2"></i>Call <?php echo hms_e($phone); ?></a>
                    <a class="btn btn-outline-light btn-lg rounded-pill px-4" href="#services">Our Services</a>
                </div>
            </div>
            <div class="col-lg-5 pb-5">
                <div class="hero-card">
                    <h5 class="fw-bold mb-2" style="color:var(--deep)">We are here for you</h5>
                    <div class="row-item"><span class="icon-bubble red"><i class="bi bi-person-walking"></i></span><div><strong>Walk in or come by appointment</strong><div class="small text-muted">Open six days a week, morning to evening</div></div></div>
                    <div class="row-item"><span class="icon-bubble green"><i class="bi bi-capsule"></i></span><div><strong>Pharmacy inside the clinic</strong><div class="small text-muted">Medicines ready right after your consultation</div></div></div>
                    <div class="row-item"><span class="icon-bubble"><i class="bi bi-clipboard2-pulse"></i></span><div><strong>Same-day lab results</strong><div class="small text-muted">Sent directly to your doctor's screen</div></div></div>
                </div>
            </div>
        </div>
    </div>
</header>

<div class="container stats">
    <div class="row g-3">
        <div class="col-6 col-lg-3"><div class="stat-box"><strong><?php echo max(1, $stats['doctors']); ?>+</strong><span>Doctors</span></div></div>
        <div class="col-6 col-lg-3"><div class="stat-box"><strong><?php echo max(1, $stats['departments']); ?></strong><span>Departments</span></div></div>
        <div class="col-6 col-lg-3"><div class="stat-box"><strong><?php echo max(1, $stats['tests']); ?>+</strong><span>Laboratory tests</span></div></div>
        <div class="col-6 col-lg-3"><div class="stat-box"><strong><?php echo max(1, $stats['medicines']); ?>+</strong><span>Medicines in our pharmacy</span></div></div>
    </div>
</div>

<section id="services">
    <div class="container">
        <div class="section-title text-center mb-5">
            <div class="eyebrow justify-content-center"><i class="bi bi-grid"></i> What we offer</div>
            <h2 class="mt-2">Complete outpatient care and a pharmacy</h2>
            <p class="mx-auto">From your first check-up to your last dose of medicine, reception, doctors, laboratory and pharmacy work together in one system.</p>
        </div>
        <div class="row g-4">
            <?php foreach ($services as $s) { $isPharmacy = $s[1] === 'Pharmacy'; ?>
                <div class="col-sm-6 col-lg-3">
                    <div class="service-card<?php echo $isPharmacy ? ' pharmacy' : ''; ?>">
                        <span class="icon-bubble"><i class="bi <?php echo hms_e($s[0]); ?>"></i></span>
                        <h3><?php echo hms_e($s[1]); ?></h3>
                        <p><?php echo hms_e($s[2]); ?></p>
                    </div>
                </div>
            <?php } ?>
        </div>
    </div>
</section>

<section id="pharmacy" class="pharmacy-band">
    <div class="container">
        <div class="row g-5 align-items-center">
            <div class="col-lg-5">
                <div class="pharmacy-visual">
                    <div class="big-icon"><i class="bi bi-capsule-pill"></i></div>
                    <h3 class="fw-bold mt-3"><?php echo hms_e(HMS_BRAND_SHORT === 'BAYNAX' ? 'Baynax' : HMS_BRAND_SHORT); ?> Pharmacy</h3>
                    <p class="mt-2" style="color:#d7f0e8">A pharmacy inside the clinic. Your doctor sends the prescription electronically - just go to the pharmacy counter to pay and collect.</p>
                    <div class="hours mt-4"><i class="bi bi-clock me-2" style="color:#86efac"></i><?php echo hms_e(HMS_BRAND_HOURS); ?></div>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="section-title mb-4">
                    <div class="eyebrow"><i class="bi bi-capsule"></i> Our pharmacy</div>
                    <h2 class="mt-2">The right medicine, explained clearly</h2>
                </div>
                <div class="row">
                    <?php foreach ($pharmacyPoints as $pt) { ?>
                        <div class="col-md-6">
                            <div class="point"><span class="icon-bubble green"><i class="bi <?php echo hms_e($pt[0]); ?>"></i></span><div><h4><?php echo hms_e($pt[1]); ?></h4><p><?php echo hms_e($pt[2]); ?></p></div></div>
                        </div>
                    <?php } ?>
                </div>
            </div>
        </div>
    </div>
</section>

<?php if ($doctors) { ?>
<section id="doctors">
    <div class="container">
        <div class="section-title text-center mb-5">
            <div class="eyebrow justify-content-center"><i class="bi bi-people"></i> Our team</div>
            <h2 class="mt-2">Meet our doctors</h2>
            <p class="mx-auto">Experienced general practitioners and specialists, supported by our reception, laboratory and pharmacy staff.</p>
        </div>
        <div class="row g-4 justify-content-center">
            <?php foreach (array_slice($doctors, 0, 8) as $doc) { ?>
                <div class="col-sm-6 col-lg-3">
                    <div class="doctor-card">
                        <div class="doctor-avatar"><?php echo hms_e(baynax_initials($doc['doctorName'])); ?></div>
                        <h5><?php echo hms_e($doc['doctorName']); ?></h5>
                        <small><?php echo hms_e(trim((string) $doc['specilization']) !== '' ? $doc['specilization'] : 'General Practitioner'); ?></small>
                    </div>
                </div>
            <?php } ?>
        </div>
    </div>
</section>
<?php } ?>

<section id="visit" class="bg-mint">
    <div class="container">
        <div class="section-title text-center mb-5">
            <div class="eyebrow justify-content-center"><i class="bi bi-signpost-2"></i> Your visit</div>
            <h2 class="mt-2">How a visit works</h2>
        </div>
        <div class="row g-4 steps">
            <div class="col-md-6 col-lg-3"><div class="step"><h5>Reception</h5><p>Register or give your patient number. Your vital signs are taken and the consultation fee is paid.</p></div></div>
            <div class="col-md-6 col-lg-3"><div class="step"><h5>See the doctor</h5><p>The doctor examines you and records everything in your electronic file.</p></div></div>
            <div class="col-md-6 col-lg-3"><div class="step"><h5>Tests if needed</h5><p>Laboratory and imaging tests are paid at reception and results go straight to your doctor.</p></div></div>
            <div class="col-md-6 col-lg-3"><div class="step"><h5>Collect medicines</h5><p>Your prescription is already at the pharmacy - pay, collect and get advice on how to take it.</p></div></div>
        </div>
    </div>
</section>

<section id="about">
    <div class="container">
        <div class="row g-5 align-items-center">
            <div class="col-lg-6">
                <div class="eyebrow"><i class="bi bi-info-circle"></i> About us</div>
                <h2 class="fw-bold mt-2" style="color:var(--deep)">About <?php echo hms_e($brandName); ?></h2>
                <p class="mt-3 text-muted" style="line-height:1.8"><?php echo hms_e($aboutText !== '' ? $aboutText : $brandName . ' is an outpatient clinic with its own laboratory and pharmacy. We bring consultations, specialist clinics, tests and medicines together in one place, so every patient receives complete, coordinated and affordable care - and goes home the same day.'); ?></p>
            </div>
            <div class="col-lg-6">
                <div class="row g-3">
                    <div class="col-6"><div class="contact-card"><span class="icon-bubble"><i class="bi bi-shield-check"></i></span><h6 class="fw-bold mt-3">Safe records</h6><p class="small text-muted mb-0">Every visit, result and prescription kept securely in one electronic file.</p></div></div>
                    <div class="col-6"><div class="contact-card"><span class="icon-bubble green"><i class="bi bi-cash-coin"></i></span><h6 class="fw-bold mt-3">Clear billing</h6><p class="small text-muted mb-0">Printed receipts for every payment - Cash, Telesom, Somtel or bank.</p></div></div>
                    <div class="col-6"><div class="contact-card"><span class="icon-bubble"><i class="bi bi-people"></i></span><h6 class="fw-bold mt-3">Caring team</h6><p class="small text-muted mb-0">Doctors, reception, lab and pharmacy staff working as one team.</p></div></div>
                    <div class="col-6"><div class="contact-card"><span class="icon-bubble green"><i class="bi bi-lightning-charge"></i></span><h6 class="fw-bold mt-3">Less waiting</h6><p class="small text-muted mb-0">Your file moves between departments instantly - no running with papers.</p></div></div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php if ($galleryImages) { ?>
<section id="gallery" class="bg-mint">
    <div class="container">
        <div class="section-title text-center mb-5"><div class="eyebrow justify-content-center"><i class="bi bi-images"></i> Gallery</div><h2 class="mt-2">Inside <?php echo hms_e($brandName); ?></h2></div>
        <div class="row g-3">
            <?php foreach (array_slice($galleryImages, 0, 9) as $img) { ?>
                <div class="col-sm-6 col-lg-4"><img class="gallery-img" loading="lazy" src="assets/images/baynax-gallery/<?php echo hms_e(rawurlencode($img)); ?>" alt="<?php echo hms_e($brandName); ?>"></div>
            <?php } ?>
        </div>
    </div>
</section>
<?php } ?>

<section id="contact">
    <div class="container">
        <div class="cta d-flex flex-wrap align-items-center justify-content-between gap-3 mb-5">
            <div><h3 class="fw-bold mb-1">Want to see a doctor today?</h3><div style="color:#d7f0e8">Call us or simply walk in during opening hours.</div></div>
            <a class="btn btn-green btn-lg rounded-pill px-4" href="tel:<?php echo hms_e(preg_replace('/[^0-9+]/', '', $phone)); ?>"><i class="bi bi-telephone-fill me-2"></i><?php echo hms_e($phone); ?></a>
        </div>
        <div class="row g-4">
            <div class="col-lg-7">
                <div class="row g-3">
                    <div class="col-md-4"><div class="contact-card"><span class="icon-bubble"><i class="bi bi-geo-alt"></i></span><div class="small text-muted mt-3">Address</div><strong><?php echo hms_e($address); ?></strong></div></div>
                    <div class="col-md-4"><div class="contact-card"><span class="icon-bubble"><i class="bi bi-telephone"></i></span><div class="small text-muted mt-3">Phone</div><strong><?php echo hms_e($phone); ?></strong></div></div>
                    <div class="col-md-4"><div class="contact-card"><span class="icon-bubble"><i class="bi bi-envelope"></i></span><div class="small text-muted mt-3">Email</div><strong class="text-break"><?php echo hms_e($email); ?></strong></div></div>
                    <div class="col-12"><div class="contact-card"><span class="icon-bubble green"><i class="bi bi-clock"></i></span><div class="small text-muted mt-3">Opening hours</div><strong><?php echo hms_e(HMS_BRAND_HOURS); ?></strong></div></div>
                </div>
            </div>
            <div class="col-lg-5">
                <div class="contact-card">
                    <h3 class="h5 fw-bold mb-3" style="color:var(--deep)">Send us a message</h3>
                    <form method="post">
                        <?php echo hms_csrf_field(); ?>
                        <div class="mb-3"><input class="form-control" name="fullname" placeholder="Full name" required></div>
                        <div class="mb-3"><input class="form-control" type="email" name="emailid" placeholder="Email address" required></div>
                        <div class="mb-3"><input class="form-control" type="tel" name="mobileno" placeholder="Phone number" required></div>
                        <div class="mb-3"><textarea class="form-control" name="description" rows="4" placeholder="How can we help?" required></textarea></div>
                        <button class="btn btn-brand rounded-pill px-4" type="submit" name="submit"><i class="bi bi-send me-2"></i>Send message</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</section>

<footer class="pt-5 pb-4">
    <div class="container">
        <div class="row g-4">
            <div class="col-lg-5">
                <img src="assets/images/baynax-logo-full-light.png?v=3" alt="<?php echo hms_e($brandName); ?>" style="height:52px">
                <p class="small mt-3"><?php echo hms_e(HMS_BRAND_SLOGAN); ?>. An outpatient clinic with its own laboratory and pharmacy - consultations, tests and medicines in one place.</p>
            </div>
            <div class="col-6 col-lg-2"><h6>Clinic</h6><ul class="list-unstyled small lh-lg"><li><a href="#services">Services</a></li><li><a href="#doctors">Doctors</a></li><li><a href="#visit">Your visit</a></li><li><a href="#about">About us</a></li></ul></div>
            <div class="col-6 col-lg-2"><h6>Pharmacy</h6><ul class="list-unstyled small lh-lg"><li><a href="#pharmacy">Prescriptions</a></li><li><a href="#pharmacy">Medicines</a></li><li><a href="#contact">Opening hours</a></li></ul></div>
            <div class="col-lg-3"><h6>Staff</h6><p class="small">Doctors, laboratory, reception and pharmacy staff sign in to the clinic system here.</p><a class="btn btn-brand btn-sm rounded-pill px-3" href="hms/login.php"><i class="bi bi-box-arrow-in-right me-1"></i> Staff Login</a></div>
        </div>
        <hr style="border-color:rgba(255,255,255,.12)">
        <div class="small d-flex flex-wrap justify-content-between gap-2"><span>&copy; <?php echo date('Y'); ?> <?php echo hms_e($brandName); ?>. All rights reserved.</span><span><?php echo hms_e($address); ?></span></div>
    </div>
</footer>

<a class="btn btn-green rounded-pill shadow floating-call d-lg-none" href="tel:<?php echo hms_e(preg_replace('/[^0-9+]/', '', $phone)); ?>"><i class="bi bi-telephone-fill"></i> Call</a>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
