<?php
// 授权中心公钥（仅用于验签，泄露无风险；私钥只存在授权中心）
// 授权编号与授权域名通过 .env 的 LICENSE_NO / LICENSE_DOMAIN / LICENSE_CENTER 配置
return [
    'public_key' => <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAotgEpUFowrChuSPh3Woq
iF7mOTz8VlcMMdfFNRndPRr/uncTCZac4CNQamUCWUwM//79Tv/J58dTniMr+yAi
ktgiNScHVX587r16dRZH36HhSh4fuW+gdiPt4Gu++8UlB+HOattBRADM7geWvQ29
aPI0azXdmPcAbr3ZQ7cg57C9C1y0YDdcUXMUK4RVTBRU2dn2oo+Pv88nbaPk6Zkq
Zl5hKO+jAI9ftsVzpF2NuFIYAkRZHJQBlxqukktkZ+lYELnxb8ldR9O8tKi2W4ni
WVd7SnDrAD9aOk5tYDtqqi8WKZqst9d8VIn4cim4ptb+Qfbvv/lxNH2al5MZNfHV
uQIDAQAB
-----END PUBLIC KEY-----
PEM,
];
