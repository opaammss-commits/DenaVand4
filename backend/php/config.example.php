<?php
// Copy outside the public web root and configure environment variables in hosting panel.
// Never commit real credentials. This file is documentation only; bootstrap reads env vars.
return [
 'DENAVAND_DB_HOST'=>'localhost',
 'DENAVAND_DB_NAME'=>'',
 'DENAVAND_DB_USER'=>'',
 'DENAVAND_DB_PASSWORD'=>'',
 'DENAVAND_SMS_ENDPOINT'=>'https://YOUR-SMS-PROVIDER-ENDPOINT',
 'DENAVAND_SMS_METHOD'=>'POST',
 'DENAVAND_SMS_AUTH_HEADER'=>'Authorization',
 'DENAVAND_SMS_AUTH_VALUE'=>'',
 // JSON request template; {{to}} and {{message}} are replaced with JSON string values.
 'DENAVAND_SMS_JSON_TEMPLATE'=>'{"to":{{to}},"message":{{message}}}',
 'DENAVAND_ALLOW_INSECURE_LOCAL'=>'0'
];
