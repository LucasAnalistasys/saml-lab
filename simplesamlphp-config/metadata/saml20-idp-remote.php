<?php

/**
 * IdP remoto do laboratório: MockSAML.
 * Gerado por scripts/sync-mocksaml-metadata.sh a partir do metadata público.
 * Não há SingleLogoutService nesse IdP.
 */
$metadata['https://saml.example.com/entityid'] = [
    'name' => ['en' => 'MockSAML'],
    'SingleSignOnService' => [
        [
            'Binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
            'Location' => 'http://localhost:4000/api/saml/sso',
        ],
        [
            'Binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST',
            'Location' => 'http://localhost:4000/api/saml/sso',
        ],
    ],
    'certData' => 'MIIDCTCCAfGgAwIBAgIUBKFGQaLsDxpECffKRpyUaM0YEU8wDQYJKoZIhvcNAQELBQAwFDESMBAGA1UEAwwJbG9jYWxob3N0MB4XDTI2MTIwMzE5MjA0NVoXDTM2MTEzMDE5MjA0NVowFDESMBAGA1UEAwwJbG9jYWxob3N0MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAlFPsszQRs3tU1xWZkRii+R+RlLyHuoGrcKvdtev1fK/fd01rsnFX+pH9Oeluwmqjl3TCtcB5gDnAKn5lcMKzOg12mjyS3APFPpxNYpvmgLaA2G0qfT0zZu13PEQiwJe7KN0DvSg9D15X3KeToU132niaOVG704fEoKhRcA0qIslpPUvZZwerJ2pNSO0Mdj+3IOQJ0jnnsE0ekJWZIXH9ZSYvwOrHLKFX1uO9ELZ/wsETnpsUS8DEkpkdcHbmuokZBODJrLbtUTRZaitUEtv0OgAyRCB0l8oGY4zvoX/dmuP6otuXholZ5l2UFtvHUElwu4tpf0isJ6NlaIJcyQ0atQIDAQABo1MwUTAdBgNVHQ4EFgQUN3en52evAd1SzNe7SxwA6DfpuK4wHwYDVR0jBBgwFoAUN3en52evAd1SzNe7SxwA6DfpuK4wDwYDVR0TAQH/BAUwAwEB/zANBgkqhkiG9w0BAQsFAAOCAQEANeqouhNcmd4oj+necqdJnggFzgh4E6MsobnF7D16Mkxd5m6acbv6TIaFYd7nTb8Xrt7Jer1DSwzo5i07RKNdIlj5CWGG8H6SkqkJ+aWf/ZowP9wSr1t97vnEnv8na+/M6rsdqL0CJmgUvyi4yKoHnT4EXgO0qQ5/IIiZONmtksWb8PwDX0Ob39HWo8GeE+/E8tjExQFJIfqVpDlKS/Q5XhgNcaCqedYwM+zKjf9SDCtlw9d97U/bprpVKvhliCDAH1KtNNceo8Ffdt0iFcM1qKxfHXIIs5VM7exXnzlnq4EK9ZnXMotlBonNUGzKMPfqITwUTjqxAqi8fj8lzOrPCA==',
];
