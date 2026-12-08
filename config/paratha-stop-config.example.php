<?php

/*
 * Paratha Stop website settings for submission.php.
 *
 * Copy this to paratha-stop-config.php and upload it to the cPanel HOME folder
 * (the folder that contains public_html), NOT into public_html itself.
 * submission.php looks for it in each folder above the website, so one copy in
 * the home folder serves both the live site and staging.
 *
 * Never commit the real file to Git.
 */

return [
    'smtp' => [
        'host' => 'smtp.example.com',
        'port' => 587,
        'username' => 'replace-with-smtp-username',
        'password' => 'replace-with-smtp-password',
        'encryption' => 'tls', // 'tls' = STARTTLS on 587, 'ssl' = SMTPS on 465
        'from_address' => 'website@parathastop.co.uk',
        'from_name' => 'Paratha Stop Website',
    ],
    'recaptcha' => [
        'secret_key' => 'replace-with-recaptcha-secret-key',
        'minimum_score' => 0.5,
        'action' => 'franchise_enquiry',
        // Every hostname allowed to submit the form, including staging.
        'allowed_hostnames' => ['parathastop.co.uk', 'www.parathastop.co.uk'],
    ],
    'recipient' => [
        'address' => 'parathastop@chef.net',
        'name' => 'Paratha Stop Franchise Team',
    ],
];
