<?php
// 生成带 SAN 的自签证书 v2（pkey_export 必须带 config 参数）
$conf = 'D:/wnmp/nginx/conf/cert/plm/san.cnf';
$configArgs = ['config' => $conf, 'digest_alg' => 'sha256'];
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + $configArgs);
if (!$key) { echo "key 生成失败\n"; exit(1); }
$dn = ['commonName' => 'xianfeng.local', 'organizationName' => 'Xianfeng', 'countryName' => 'CN'];
$csr = openssl_csr_new($dn, $key, $configArgs);
if (!$csr) { echo "csr 生成失败\n"; exit(1); }
$cert = openssl_csr_sign($csr, null, $key, 3650, $configArgs);
if (!$cert) { echo "证书签名失败\n"; exit(1); }
openssl_x509_export($cert, $certOut);
$keyOut = '';
if (!openssl_pkey_export($key, $keyOut, null, $configArgs)) { echo "key 导出失败\n"; exit(1); }
$certFile = 'D:/wnmp/nginx/conf/cert/plm/plm_san.pem';
$keyFile = 'D:/wnmp/nginx/conf/cert/plm/plm_san.key';
file_put_contents($certFile, $certOut);
file_put_contents($keyFile, $keyOut);
echo "✅ 证书: " . filesize($certFile) . "B / key: " . filesize($keyFile) . "B\n";
echo 'SAN: ' . json_encode(openssl_x509_parse($cert)['extensions']['subjectAltName'] ?? '', JSON_UNESCAPED_SLASHES) . "\n";
