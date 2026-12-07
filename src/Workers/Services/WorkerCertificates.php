<?php

namespace MM\Aeris\Workers\Services;

use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Exceptions\WorkerBundleFailure;

class WorkerCertificates
{
    /**
     * Issue independent server/client identities, discarding the CA signing key.
     *
     * @param  string  $host  Validated worker hostname or IP SAN.
     * @param  WorkerPrivateFiles  $files  Private OpenSSL configuration workspace.
     * @return array{ca_cert: string, server_cert: string, server_key: string, client_cert: string, client_key: string} Private identities.
     */
    public function generate(string $host, WorkerPrivateFiles $files): array
    {
        $host = trim($host, '[]');
        $san = filter_var($host, FILTER_VALIDATE_IP) ? 'IP:'.$host : 'DNS:'.$host;
        $config = $files->write('openssl.cnf', "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n[server]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nsubjectAltName=".$san."\n[client]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=clientAuth\n");
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072];
        $caKey = openssl_pkey_new($options);
        $caRequest = $caKey ? openssl_csr_new(['commonName' => 'Aeris worker CA'], $caKey, $options) : false;
        $ca = $caRequest ? openssl_csr_sign($caRequest, null, $caKey, 3650, $options + ['x509_extensions' => 'ca'], random_int(1, PHP_INT_MAX)) : false;
        if (! $ca || ! openssl_x509_export($ca, $caPem)) {
            throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.could-not-generate-worker-certificates-check-the'));
        }
        $identity = ['ca_cert' => $caPem];
        foreach (['server' => $host, 'client' => 'Aeris portal'] as $type => $name) {
            $key = openssl_pkey_new($options);
            $csr = $key ? openssl_csr_new(['commonName' => $name], $key, $options) : false;
            $certificate = $csr ? openssl_csr_sign($csr, $ca, $caKey, 825, $options + ['x509_extensions' => $type], random_int(1, PHP_INT_MAX)) : false;
            if (! $certificate || ! openssl_x509_export($certificate, $pem) || ! openssl_pkey_export($key, $private, null, $options)) {
                throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.could-not-generate-worker-certificates-check-the'));
            }
            $identity[$type.'_cert'] = $pem;
            $identity[$type.'_key'] = $private;
        }

        return $identity;
    }
}
