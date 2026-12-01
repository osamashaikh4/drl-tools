<?php
// Copy this file to config.php (which is not committed) and fill it in.
// RMan reaches every DB VM in conn.php over WinRM with this one admin account. The account must be
// in ORA_DBA on the VMs so that "rman target /" and "sqlplus / as sysdba" work.
return [
    'user'      => 'Administrator',        // or HOSTNAME\user / DOMAIN\user
    'password'  => 'change-me',
    'ggsci_dir' => 'E:\goldengate',       // folder of ggsci.exe on the VMs
    'ddb_dir'   => 'E:\DBB',              // step 1 empties log and the branch folder chosen on the page (not deeper)
    'drives'    => ['C:', 'E:'],           // drives whose space is shown
    // Never deleted by step 1, whatever their date (Oracle data, control and parameter files).
    'keep_ext'  => ['.dbf', '.ctl', '.ora'],
];
