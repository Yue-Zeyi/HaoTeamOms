<?php
// 更新包验签公钥（与授权私钥独立；仅用于校验授权中心下发的更新 manifest）
// 私钥只存在授权中心 storage/keys/update_private.pem
return [
    'key_id' => 'u1',
    'public_key' => <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEAn4El/g6ukeYfTv4P627n
9gNRU0BHSpS/xiN8TeIbOURIlMMxsxgUedHb44cn4J5A+JvngREBbYOXACnWtzHT
n31I8ueu/dzr1iZISjcAzhzVfFN6dERCj4VRGvjteimxXOVi69lIKlucBw3mEOXq
oZcY8mONgltus9da/A1qJ9VM8MyeJxLE4GFc9zQ4uFmdoZmJMMcVenEUw74Nb7TH
oEQ3qPOksGfIPHXixDNLT/LOPi9K0iyHwigkuEPNspaGhnzrSA6ExmsHxfemQmXe
Tbvs6BRoX8OaA0SQBGHIAAqFCjMRAxVB1nz+ZkDr0Byu0XaVSyEmNQ5F9OB25kng
vJZRwBDAiu0WDEVFUf7axJZvoASY8vIqNGHOWrOUkhzbAmI2ktNOkxIGlTD8QWQW
O4j+c9NbeD8G14C9p6QnLKLmYcz0qrW9HTTSp4FDxEHh+Oweobc+Aak0yCHadHIh
6dC3Q+8h7c8eczEKDhPB+EVC9GfoMQwv1BkkHBkBzbRXAgMBAAE=
-----END PUBLIC KEY-----
PEM,
];
