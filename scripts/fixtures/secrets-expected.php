<?php
// The values main at commit 1a1af72 made (BMS_SECRETS_TEST_PRINT=1), and
// the secrets the v0.8.7 and v0.8.3 builds sealed (BMS_SECRETS_TEST_PRINT=sealed),
// each with BMS_SECRETS_TEST_SOURCE set to that tree: see scripts/secrets-test.php.
return [
'main' => array (
  'installer' => 
  array (
    'SMTP key' => 'ok: bb325acaa9bb633f27f9445c0e783bd67ae7fa85b3b5855b42934be704326290',
    'SMTP storage available' => 'yes',
    'SMTP sealed' => 'ok: bms-enc:v1:{"version":1,"cipher":"aes-256-gcm","iv":"d07JQ9kBvngxlz23","tag":"nkT47uV8taWGGGdVNEPC3A==","ciphertext":"f21UF9PF/JTMs7ZwYpVah38TIjv8eoGfX9KXTYgsjgEApc3Ac642EKg8zEDYR871NRo="}',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'ok: fab68278128d2962dc56087f167e6708916977f5752e3f528800aead4c6240fc',
    'ActivityPub sealed' => 'ok: {"version":1,"cipher":"aes-256-gcm","iv":"w6U4gyxyCHM58C8z","tag":"peDrK1+5DqFhFxVcJu2DNA==","ciphertext":"kY0zkiGe0Y+VuXbTwRZjTEYzcOz/P8zrxq4r0inStNn73awTmG35SbFgSI3FqVqmM4yCu/qthmwcZcvQjGDw+z3M9plKS7tMtzrH6SIH97rt/P6jvn/Ut/gz+ebjn+vKKfq6UvhlMq/+8uIztT/YeTuly7gi"}',
    'form token key' => '868a4bbad31d094bebb4976cd73a469de892f494054d328a24534d49b00325f1',
    'form token signature' => 'b4d422410743b383ee0b0b261460d683223a83e33b2fab8cb9d7dd1d504851e6',
  ),
  'exactly 32' => 
  array (
    'SMTP key' => 'ok: 01f06761381c4c965aa5cc6179e67408ed93d2ecc366b4e6c95033c48a2c55b9',
    'SMTP storage available' => 'yes',
    'SMTP sealed' => 'ok: bms-enc:v1:{"version":1,"cipher":"aes-256-gcm","iv":"S2lvYdC8ZAhBze3x","tag":"ZWbIOAjfTxw7WgZsADKfFA==","ciphertext":"qhJPpXZb8uSapjl7txl5T4gQlpyEOwGg40jI/sIEzn99BoonzbArMGzy+RUTtJ2Nlcs="}',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'ok: bcbc52e3c44defa41486134bf3738d6440146cc2d4c451858b52504971569c7b',
    'ActivityPub sealed' => 'ok: {"version":1,"cipher":"aes-256-gcm","iv":"R7T+wR30P/+m6/Um","tag":"EQBnnxD0BaH2/h+sVKvSkg==","ciphertext":"8//OP8kM9Zbn/FheEg/0klDn1XPE8gppoMW3eMZj5T+Fjtwvzwy63zefv4smv2DbMWBT+IIJ425Wl+rPplhZGoOFsrovREJVT+58G7toZhrWVtWZ2Rhd8IO6GUnr5vHV0ptCqPjPnnY29DoAZXpb0rwa9Mep"}',
    'form token key' => 'c830380c4ec12cefd50c65dba3744a7fb764f354a9949b4d05eea12b07683de3',
    'form token signature' => 'e8b5bd48144a454fd723a2adf217564bc13862b5f38bbd4e0118e99ece9a69b2',
  ),
  'spaces around' => 
  array (
    'SMTP key' => 'ok: 01f06761381c4c965aa5cc6179e67408ed93d2ecc366b4e6c95033c48a2c55b9',
    'SMTP storage available' => 'yes',
    'SMTP sealed' => 'ok: bms-enc:v1:{"version":1,"cipher":"aes-256-gcm","iv":"bPhTs+u60begyWLu","tag":"L+sbtcVJEqjkU6Q7ZME3vw==","ciphertext":"Can15EzLjof2sWQT3cM5QHORtBxJ+tg9xxB3Ix3FaPSdDSpfnfeVI+f4VDGsPkHIdtY="}',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'ok: bcbc52e3c44defa41486134bf3738d6440146cc2d4c451858b52504971569c7b',
    'ActivityPub sealed' => 'ok: {"version":1,"cipher":"aes-256-gcm","iv":"EsEqNArYthoqRLf/","tag":"eDuau+N3MsAIzVbKRzOsAw==","ciphertext":"el8kK7LAvo6Dd5CjjLeN633DqtIRBMEARP0OICIL0AjmDd5hW2/CRAQNYKmlLWQzpjlITH6BTgcUYTCvkPpipT29wjz90R7Wm/AGR9X5OF93ZYncTNTBnXJnhQySHOsaH+kJ8rkNsuCW1IuhbggCj7s5yUU9"}',
    'form token key' => 'c830380c4ec12cefd50c65dba3744a7fb764f354a9949b4d05eea12b07683de3',
    'form token signature' => 'e8b5bd48144a454fd723a2adf217564bc13862b5f38bbd4e0118e99ece9a69b2',
  ),
  'unusual' => 
  array (
    'SMTP key' => 'ok: 0d920adf43e7c3238c4e5242bb92b2ab7d2f7237759379caf9d5a074979a3646',
    'SMTP storage available' => 'yes',
    'SMTP sealed' => 'ok: bms-enc:v1:{"version":1,"cipher":"aes-256-gcm","iv":"/53/j+TNnCR847Rc","tag":"xNugm6sA+8zqdCklvISZ8A==","ciphertext":"Tu+QumpyWsbxn+hq2Y9+yCSe6Nbxx6O5IQTuSQQrkyzSJL80wWAAZTe2k2SSKKwfvhE="}',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'ok: 0da2e36da0cfaf443e2f3bca89f5abbc852e3ecc80c9dd22fa78c81d58a689e9',
    'ActivityPub sealed' => 'ok: {"version":1,"cipher":"aes-256-gcm","iv":"evEeAAowJdoNhBzr","tag":"zuP67u40jHG/rnLxdIDb0A==","ciphertext":"7G9DmcwZpX4yVwAJPVtA+QtbcxiMrZkOWTdr5QgCizraYFGLuF8kg3k3wRe5J2d4TGsdCklxYlcCgJ3BnBYkainSJmSqCOIeBWidyMsZPjnha/n0YezusXzOcOX56Y9BCnKfJotwzU4998HPcAspEQj93m7s"}',
    'form token key' => '33608adfe8ee3f7e7db5f007c35a04535209fc24ef83b4c59fefcb077fb3dd10',
    'form token signature' => '965618bdbb0b98a934d36dc1802201f3c8575ac4cb8985afd4934e51aae8d673',
  ),
  'short' => 
  array (
    'SMTP key' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
    'SMTP storage available' => 'no',
    'SMTP sealed' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    'ActivityPub sealed' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    'form token key' => '',
    'form token signature' => '',
  ),
  'placeholder' => 
  array (
    'SMTP key' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
    'SMTP storage available' => 'no',
    'SMTP sealed' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    'ActivityPub sealed' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    'form token key' => '',
    'form token signature' => '',
  ),
  'empty' => 
  array (
    'SMTP key' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
    'SMTP storage available' => 'no',
    'SMTP sealed' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    'ActivityPub sealed' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    'form token key' => '',
    'form token signature' => '',
  ),
  'cases' => 
  array (
    'installer' => 
    array (
      'open: SMTP password' => 'ok: smtp pässword with spaces & symbols !@#$%^&*()	"\'',
      'open: SMTP password saved before encryption' => 'ok: plain old password',
      'open: no SMTP password' => 'ok: ',
      'open: ActivityPub key' => 'ok: -----BEGIN PRIVATE KEY-----
MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC7fixturekey
-----END PRIVATE KEY-----
',
      'open: ActivityPub key with its key' => 'ok: -----BEGIN PRIVATE KEY-----
MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC7fixturekey
-----END PRIVATE KEY-----
',
      'open: ActivityPub key with another key' => 'RuntimeException: The ActivityPub private key could not be decrypted.',
      'open: ActivityPub key with a 16-byte key' => 'InvalidArgumentException: ActivityPub private-key decryption requires a 32-byte key.',
      'open: sealing an ActivityPub key with a 16-byte key' => 'InvalidArgumentException: ActivityPub private-key encryption requires a 32-byte key.',
      'open: SMTP password of another format' => 'RuntimeException: The saved SMTP password has an unknown format.',
      'open: SMTP password of another version' => 'RuntimeException: The saved SMTP password has an unknown format.',
      'open: SMTP password with another cipher' => 'RuntimeException: The saved SMTP password has an unknown format.',
      'open: SMTP password with a short IV' => 'RuntimeException: The saved SMTP password is damaged.',
      'open: SMTP password with a short tag' => 'RuntimeException: The saved SMTP password is damaged.',
      'open: SMTP password whose ciphertext is not base64' => 'RuntimeException: The saved SMTP password is damaged.',
      'open: SMTP password with a changed ciphertext' => 'RuntimeException: The saved SMTP password could not be decrypted with this installation\'s security salt.',
      'open: SMTP password with a changed tag' => 'RuntimeException: The saved SMTP password could not be decrypted with this installation\'s security salt.',
      'open: SMTP password with a changed IV' => 'RuntimeException: The saved SMTP password could not be decrypted with this installation\'s security salt.',
      'open: ActivityPub key of another format' => 'RuntimeException: The encrypted ActivityPub private key format is invalid.',
      'open: ActivityPub key of another version' => 'RuntimeException: The encrypted ActivityPub private key format is invalid.',
      'open: ActivityPub key with another cipher' => 'RuntimeException: The encrypted ActivityPub private key format is invalid.',
      'open: ActivityPub key with a short IV' => 'RuntimeException: The encrypted ActivityPub private key payload is invalid.',
      'open: ActivityPub key with a short tag' => 'RuntimeException: The encrypted ActivityPub private key payload is invalid.',
      'open: ActivityPub key whose ciphertext is not base64' => 'RuntimeException: The encrypted ActivityPub private key payload is invalid.',
      'open: ActivityPub key with a changed ciphertext' => 'RuntimeException: The ActivityPub private key could not be decrypted.',
      'open: ActivityPub key with a changed tag' => 'RuntimeException: The ActivityPub private key could not be decrypted.',
      'open: ActivityPub key with a changed IV' => 'RuntimeException: The ActivityPub private key could not be decrypted.',
    ),
    'exactly 32' => 
    array (
      'open: SMTP password sealed with the installer salt' => 'RuntimeException: The saved SMTP password could not be decrypted with this installation\'s security salt.',
      'open: ActivityPub key sealed with the installer salt' => 'RuntimeException: The ActivityPub private key could not be decrypted.',
    ),
    'short' => 
    array (
      'open: SMTP password sealed with the installer salt' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
      'open: ActivityPub key sealed with the installer salt' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    ),
  ),
),
'v0.8.7' => array (
  'installer' => 
  array (
    'SMTP key' => 'ok: bb325acaa9bb633f27f9445c0e783bd67ae7fa85b3b5855b42934be704326290',
    'SMTP storage available' => 'yes',
    'SMTP sealed' => 'ok: bms-enc:v1:{"version":1,"cipher":"aes-256-gcm","iv":"zDWVxOSsGB+FayX5","tag":"BviCFB/+pJsxwWgUN2U68Q==","ciphertext":"LJwUoi6uzbytly6LCeAUrx2ZHLNROAc9Co+bxwkp0sJI98F45MtgyTA1p/kgO608dOE="}',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'ok: fab68278128d2962dc56087f167e6708916977f5752e3f528800aead4c6240fc',
    'ActivityPub sealed' => 'ok: {"version":1,"cipher":"aes-256-gcm","iv":"O9g/ns8D8AAjIXiG","tag":"DOCib1jezZQVeYBTFDSTHQ==","ciphertext":"+/5z/ggiuo7mtSh+ulepHNO/HWbRvGf4U8Pl2IzcipZm/fCKRxQnwcIl4a6KcLqFwkPzVvVLSADOXIaeWYp0kY8MsNhFxbFuBp1qtRJPw9U4WWaa0q+Ipkzt3OJmkEGnyNVy9D5VXgCljb1otMQ5MyQGzMQI"}',
  ),
  'exactly 32' => 
  array (
    'SMTP key' => 'ok: 01f06761381c4c965aa5cc6179e67408ed93d2ecc366b4e6c95033c48a2c55b9',
    'SMTP storage available' => 'yes',
    'SMTP sealed' => 'ok: bms-enc:v1:{"version":1,"cipher":"aes-256-gcm","iv":"Boe31dJTEVYZuGMZ","tag":"kQnXooqfHgIeqdF6ggfldw==","ciphertext":"pqE2aC0UG8bmGCohBsygmoC3Y3I/vwTZBItz1H2PBUJN+Yx5Q9NF8imCTgXhUiJ1FM0="}',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'ok: bcbc52e3c44defa41486134bf3738d6440146cc2d4c451858b52504971569c7b',
    'ActivityPub sealed' => 'ok: {"version":1,"cipher":"aes-256-gcm","iv":"hQCy5UX3XFAjTCvN","tag":"aKo/MJYsXzB81fZcauwqiw==","ciphertext":"t3arMZeAk8T9pICPfM/QI6fI3D1Ci8q6Uf1ivHnykU27Z7KNMBlsVLw2feEs5XhNpm9ShzB1Z2qdwjUVi6g+Yumnffkcj2fOrATYk8BzMi6rINFMmCD7pWUX7OIAtnaWkcZJem/w0LHKuOU4PBkrwicgZ/Ms"}',
  ),
  'spaces around' => 
  array (
    'SMTP key' => 'ok: 01f06761381c4c965aa5cc6179e67408ed93d2ecc366b4e6c95033c48a2c55b9',
    'SMTP storage available' => 'yes',
    'SMTP sealed' => 'ok: bms-enc:v1:{"version":1,"cipher":"aes-256-gcm","iv":"K8kgvK+NohzxuT6A","tag":"WF0qQfAsuDisSxpX7zzenA==","ciphertext":"FfK5RJWTCLa8y6sRy/xheF53p9KUmY8I49IgUaOb6/3SS04rahquUXmwp86EtGNc/qQ="}',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'ok: bcbc52e3c44defa41486134bf3738d6440146cc2d4c451858b52504971569c7b',
    'ActivityPub sealed' => 'ok: {"version":1,"cipher":"aes-256-gcm","iv":"+4MgyfygZkZjLjTv","tag":"57BkzKwDjuPr9H57ASvipg==","ciphertext":"/bycrivl+Q5FGC+Vm+0dZ9DV3Mt86gF0VJmT0V2tbdBauPtt4oshUOlnKtl84Yjj3riAiIJ8xVgYe6nMzZavkFSssGcNIVQ01HKhZTUDMhYix6Y6mvg195WHbPAM0fhLxHDVFKO0l5D4BVi0CUrX+yVKCGXh"}',
  ),
  'unusual' => 
  array (
    'SMTP key' => 'ok: 0d920adf43e7c3238c4e5242bb92b2ab7d2f7237759379caf9d5a074979a3646',
    'SMTP storage available' => 'yes',
    'SMTP sealed' => 'ok: bms-enc:v1:{"version":1,"cipher":"aes-256-gcm","iv":"NaibNgRtntcbWAkQ","tag":"SxLsAoH8p/ekZAr8BxJKuQ==","ciphertext":"JTCIIdEZD+tqsReqZts1w1N1GUXscjlrcILFakAWZdpsR9115+tebVvke+aC/30HktE="}',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'ok: 0da2e36da0cfaf443e2f3bca89f5abbc852e3ecc80c9dd22fa78c81d58a689e9',
    'ActivityPub sealed' => 'ok: {"version":1,"cipher":"aes-256-gcm","iv":"8Uw7gfT+nFlSIcE7","tag":"1huDQaVrB3nPHYelvFMGzA==","ciphertext":"QIpzyTxw43LpqdJNZVCG5UdVI2ge3hXiEhi7r1NM8dgmczWQjGVyUqdI0/Ay07qkmdcyJp9vw+lwN094ousfC1sZenR8KNyn3e308BzYOlYmlntyfDGm3Teq+5KgGpqSd51Z20poix4nkro7Dl3VodarXFc1"}',
  ),
  'short' => 
  array (
    'SMTP key' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
    'SMTP storage available' => 'no',
    'SMTP sealed' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    'ActivityPub sealed' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
  ),
  'placeholder' => 
  array (
    'SMTP key' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
    'SMTP storage available' => 'no',
    'SMTP sealed' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    'ActivityPub sealed' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
  ),
  'empty' => 
  array (
    'SMTP key' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
    'SMTP storage available' => 'no',
    'SMTP sealed' => 'RuntimeException: Bonumark Stream stores the SMTP password only when _bonumark_stream/config.php has a security_salt of at least 32 characters.',
    'SMTP sealed, empty password' => 'ok: ',
    'ActivityPub key' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    'ActivityPub sealed' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
  ),
),
'v0.8.3' => array (
  'installer' => 
  array (
    'ActivityPub key' => 'ok: fab68278128d2962dc56087f167e6708916977f5752e3f528800aead4c6240fc',
    'ActivityPub sealed' => 'ok: {"version":1,"cipher":"aes-256-gcm","iv":"EU697EMZF7ssy+Ml","tag":"GquvQbnKOYRx4vxY15pZGQ==","ciphertext":"Uj/WKkB/y/JkVPfJpSN+THgu05NlpuPnu85Wzrgfg2ILo9jJ0YFbdLqJLX7vqwXmxNFQbvwzMLulK8UQhAywmLZ0g9POuDZ59AfYIEBNjQvkgadXKCdOOFaoe3jey8i45J2hcNWkFMErBM+B3Tvnt2rxfKY3"}',
  ),
  'exactly 32' => 
  array (
    'ActivityPub key' => 'ok: bcbc52e3c44defa41486134bf3738d6440146cc2d4c451858b52504971569c7b',
    'ActivityPub sealed' => 'ok: {"version":1,"cipher":"aes-256-gcm","iv":"5WBsBeFzYFnI4o9g","tag":"xem4zJDzKZc7KHMpUKAmBw==","ciphertext":"CiE2RXFWQf9eUjN0BeMaVRyHSkFTxVs29kt5tUq2JmtSlP6YKFZdoTCe2Rv69TVIAfEUooOfUX8XsJd+uvpaDWXLGC+R8Y1KXYlcYHWiTXZ1iSWdTKPrFkAbYSEzyWP0Yg7pEfNt8mVRPBJT8/RF6aXmHkb1"}',
  ),
  'spaces around' => 
  array (
    'ActivityPub key' => 'ok: bcbc52e3c44defa41486134bf3738d6440146cc2d4c451858b52504971569c7b',
    'ActivityPub sealed' => 'ok: {"version":1,"cipher":"aes-256-gcm","iv":"sVE8tLfGkUwlrP//","tag":"nCsIUeqo+PAX3lPPDKRPGw==","ciphertext":"9HGbnX2KpK6daT6eu+s1Uef4Dnd7WAgCd0kF7XUmgVo3zgeJ3lEoE7wOEDHB5ka4fnhzaKORm1EjZx7yOCzuc48bXsJWxLrXxTJCgn40FPYpIGDAlqOfFD405673SH3IhzXYMZlPdfKptvGyZ0N3juqKv92f"}',
  ),
  'unusual' => 
  array (
    'ActivityPub key' => 'ok: 0da2e36da0cfaf443e2f3bca89f5abbc852e3ecc80c9dd22fa78c81d58a689e9',
    'ActivityPub sealed' => 'ok: {"version":1,"cipher":"aes-256-gcm","iv":"e3b3ZlGSzBXQgwX5","tag":"PgyY0Wz8TSeDKpJ6uvSxhA==","ciphertext":"+fJqa6Xl7bVjJ2t3LeFCRGxBJHDfIwl06n6Lzs/KMJNlvxcc3O45kTGju0N617BXgKN6Npoe7tS17HW3M6vgv0ay+mnqXqJBY0Gk8OxsAuppEyLwTCOefUUH2TOuMGEozdnz/ZUhTzPJAnD0UN9SLiwf351p"}',
  ),
  'short' => 
  array (
    'ActivityPub key' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    'ActivityPub sealed' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
  ),
  'placeholder' => 
  array (
    'ActivityPub key' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    'ActivityPub sealed' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
  ),
  'empty' => 
  array (
    'ActivityPub key' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
    'ActivityPub sealed' => 'RuntimeException: A high-entropy installation security salt is required to protect ActivityPub signing keys.',
  ),
),
];
