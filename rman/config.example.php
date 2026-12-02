<?php
// Copy this file to config.php (which is not committed) and fill it in.
// RMan reaches every DB VM in conn.php with this one admin account (WMI over DCOM + admin shares).
// The account must be in ORA_DBA on the VMs so that "rman target /" and "sqlplus / as sysdba" work.
// Paths that differ per VM (DBB, its log and branch folder, GoldenGate) are found with Detect on the page.
return [
    'user'      => 'Administrator',        // or HOSTNAME\user / DOMAIN\user
    'password'  => 'change-me',
    'drives'    => ['C:', 'D:', 'E:'],     // drives whose space is shown (when the VM has them)
    // Never deleted by step 1, whatever their date (Oracle data, control and parameter files).
    'keep_ext'  => ['.dbf', '.ctl', '.ora'],
    // Run all: how many VMs run at the same time (each backup works on its own VM's disks).
    'parallel'  => 6,
    // Branches left out of RMan (not contacted, cannot be run), with the reason shown on the page.
    'disabled'  => [
        // '16' => 'Branch closed',
    ],
];
