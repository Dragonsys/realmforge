<?php

declare(strict_types=1);

/**
 * The tested ruleset versions: ruleset => version => file => SHA-256. The installer and the admin's ruleset switch take a
 * ruleset only when every file in its package matches one of these (unless rulesets.verify is off). Add an entry with
 * scripts/ruleset_hashes.php once a version has been tested (docs/RULESETS.md#tested-versions).
 */
return [
    'demo' => [
        '1.17.1' => [
            'README.md' => '3516d737161d5d7dc0e0a2bf1b11b67bf26487049ab4456c5e502f379ed2ffca',
            'assets/moonlit.png' => 'c2fdb8b9d9c677a67f4b43d5afc7f2635a251cc92edb6f4ee0d54665d7cb8688',
            'assets/parchment.css' => '2123051e60df0dad779ddff5ee7eb751c9d3dac44932cbb17662bb084dc12588',
            'assets/style.css' => '337216ac068e5d3289b6c62c36f9b15b0c856e3b62881b0c77abe6bcf87210ba',
            'config.php' => '07ed08b2fa1e44f5aa47a6770f3525f0c6d829b860105381fad37116b38ac57f',
            'lang/en.php' => 'def24b6ed5b5cf0eb6adc62a0bb0da39b92e9b0401dadefc964a2dcede03836e',
            'ruleset.json' => '2a1a12c3495de0c28000666318e9dfb975b5d68566b309f1e2ef4fa43c0325a8',
        ],
        '1.17.0' => [
            'README.md' => '9c95a967d906a1d9cdecac39faa6f65b79177f13fd0746bfa989280062a4e1f3',
            'assets/moonlit.png' => 'c2fdb8b9d9c677a67f4b43d5afc7f2635a251cc92edb6f4ee0d54665d7cb8688',
            'assets/parchment.css' => '2123051e60df0dad779ddff5ee7eb751c9d3dac44932cbb17662bb084dc12588',
            'assets/style.css' => '337216ac068e5d3289b6c62c36f9b15b0c856e3b62881b0c77abe6bcf87210ba',
            'config.php' => '07ed08b2fa1e44f5aa47a6770f3525f0c6d829b860105381fad37116b38ac57f',
            'lang/en.php' => 'def24b6ed5b5cf0eb6adc62a0bb0da39b92e9b0401dadefc964a2dcede03836e',
            'ruleset.json' => 'dd6d7012b589ec5fe577ad41a8c8a9a36170291cff81f6c2099fea9724c28599',
        ],
        '1.16.0' => [
            'README.md' => '9f5e48b81c09fe8089b56c65dd4758b2c4f2cd7b11a58d3f4da932eec26dbb1b',
            'assets/style.css' => 'edc2755e2a38b1b99005d04a9683a3ad3d49bb46d4e5643660697cb2db16b229',
            'config.php' => '9831965af2649b0cfa7fa5cc03ccde8dc6d5891cd81341cd5c04710bd29cbd01',
            'lang/en.php' => 'cd525b7a87fcd70e0c9f15a575381a8ab221a3a9356f9194760aa96df7c9f58d',
            'ruleset.json' => '4743f6fadbb1c7ab0adc4860688abd52b3e91956b0999d9f69f4fb1fade57c3b',
        ],
        '1.15.0' => [
            'README.md' => '78bb6a464cb3b9128e45d2b1fb663d92c51c018fbe4fca527ac3b042d26afc28',
            'assets/style.css' => 'edc2755e2a38b1b99005d04a9683a3ad3d49bb46d4e5643660697cb2db16b229',
            'config.php' => '9831965af2649b0cfa7fa5cc03ccde8dc6d5891cd81341cd5c04710bd29cbd01',
            'lang/en.php' => '6c2ec54d0e4d9afff7616b43e38392c34b4f8177afdcd3a33533ff16c236c4ad',
            'ruleset.json' => '2982c6ab287f6c4758d8c2e9b782523958170631ed94426b84466531d50df447',
        ],
        '1.14.0' => [
            'README.md' => '81f0d57f0847155a6993f5306eeda86bb75bf33c2c5baef99bfcf986cd7714e6',
            'config.php' => '9875aa12d597f14da2d93f231fea5d91b1ef5ede620503875f7048a1e938c9bd',
            'lang/en.php' => '6c2ec54d0e4d9afff7616b43e38392c34b4f8177afdcd3a33533ff16c236c4ad',
            'ruleset.json' => '78658d7fa9018cb615d03861bf040bc37bfceb84ac4733faadea5d27e322bed3',
        ],
        '1.13.0' => [
            'README.md' => '7c0226a84f84c2bfeb52936573aa88a44c910ef4f7522daf098f27b2c5d84c64',
            'config.php' => '9c260bddc9118a5bd000d9d2f20640235d70e84b7eaaf07acd3bfdff128ac4cc',
            'lang/en.php' => '3724a1d085baf67588ff9db52788a4adc267e0f3c70b58352f28eab3d71d4fc0',
            'ruleset.json' => 'bec1913d9c70738d3c4c62c5fd0fb96b7a8449a619611ad6011fba3ddb2dd3df',
        ],
        '1.12.0' => [
            'README.md' => '9a3fb5454eab550b9b194a4755f24df932723d22729641e3424669a1033ef94c',
            'config.php' => 'a7b559536d11de068738665911f4428dcac14dce81b49b38158a0cc944d41cd6',
            'lang/en.php' => '391faf2a5ff37a1748ef98c0348981900d19b94490962ad0af03fc74c1902605',
            'ruleset.json' => 'ce53f4b0d49f41580ac2ebaae5975d6c5d6909a4f8d127a424f542d5ed384ad7',
        ],
        '1.11.0' => [
            'README.md' => 'de776bf675563dc412544b6a5cc31e6769d8571a5bced49ec03babe866e7a91d',
            'config.php' => '1f2b8d5e5f179b5911a77f06445475fa3a908fcb3cac64e65c5bc6ddbd9feb1d',
            'lang/en.php' => '0cdf751a9a388be9a4eff5ecb3b1984f01f872d743605fa44fd9d9a2b3273419',
            'ruleset.json' => '7dc07384ea3422126544978bed5537f39bb0091125e251fa18add172a1b5bbfb',
        ],
        '1.10.0' => [
            'README.md' => '35b863e92d9621421cd939fd436a85d579a1d072457a06edd4a80776470473a1',
            'config.php' => '75b1135420dfb7bb2a75a86c4191a6aae7e8f8acf598df68b8e687c2a4744f30',
            'lang/en.php' => '0cdf751a9a388be9a4eff5ecb3b1984f01f872d743605fa44fd9d9a2b3273419',
            'ruleset.json' => '078b36555c4a2738eca352b190bf574b3fca9be4cd9de26ef9938b57ef4ed9c8',
        ],
        '1.9.0' => [
            'README.md' => 'd0affe75d9fbb70551035fd312bfc1028aefb891abb4fcd8d4f3930c35d31524',
            'config.php' => '3853fbe21d93d39cbd0fc782357e39da1af2e3d2c984d6b31ed4768ac49d497d',
            'lang/en.php' => '0cdf751a9a388be9a4eff5ecb3b1984f01f872d743605fa44fd9d9a2b3273419',
            'ruleset.json' => '5aeff56f9767df958ac70fcc65fcd23281bedf7b82b3f82131fd30e657b9450b',
        ],
        '1.8.0' => [
            'README.md' => 'cb66da362cda7a9a350b96e8e14621e7f68474ea1a9b19cda608901a75df101c',
            'config.php' => 'ef3092fc6f76529e15eb2462ea29d096936e284e327378149d926c253cfce5fd',
            'lang/en.php' => '0cdf751a9a388be9a4eff5ecb3b1984f01f872d743605fa44fd9d9a2b3273419',
            'ruleset.json' => '916ab9c7f082339778b873f31a81e8d658a914b4029397fd56f25be67c91f7ab',
        ],
        '1.7.0' => [
            'README.md' => '06baf96cdaa0bbe4c92216d1dfaeacc0341425512cf4ba2cc055f0f1a2387ef0',
            'config.php' => '37a37d5f66a622eca5f4a2b3e1901dfac3614681651ff02f600bf6828186ae83',
            'lang/en.php' => 'e0c864e075513aef4b5fdae74c9eabe3085d2b6e655bfb62ab221a5c519ffa94',
            'ruleset.json' => 'ef84d6b9fb95cf6b0acdcff924bca7b21d9503a8405f9135b90d60a38f6aa490',
        ],
        '1.6.1' => [
            'README.md' => '06e963ab7c3304fadbd3e28f6c35fe8bf43fa22430ca5629dbcd0c6b6cd8057f',
            'config.php' => 'da86c084e685cd4489800313e1e0eb44e12ea74d8249d82e4d88e9efdaf95f50',
            'lang/en.php' => 'e0c864e075513aef4b5fdae74c9eabe3085d2b6e655bfb62ab221a5c519ffa94',
            'ruleset.json' => 'e74d2712bd2490d0cba84462abbfc84eaed06891282b834a1954f75be9a3bf2e',
        ],
        '1.6.0' => [
            'README.md' => 'e73c7b93b74f557ea88c50fb1e5d426bd3707b33c4a55167a43c5648e13ea8ea',
            'config.php' => '337af26ab06620d5acf9198b45dea22b170adad477872e9804f799a4a97201ec',
            'lang/en.php' => 'e0c864e075513aef4b5fdae74c9eabe3085d2b6e655bfb62ab221a5c519ffa94',
            'ruleset.json' => '92246b8158bbf3e97807bb0c69d1f5050b2ed5cc249957c41ee28836489a688c',
        ],
        '1.5.1' => [
            'README.md' => '2225e85e1d5080f1599a8b52753d52dd335e38f0764f410f7ded3686bd2a1498',
            'config.php' => 'a5b876730077b95453f5b3bb5c3ef2c22f8e1c68dea34cd025f4ed916ba12531',
            'lang/en.php' => '2eefcf1d24a4c23673bfb4d1d7269baff5e793f2b0ad8ce86949fc470b9bc766',
            'ruleset.json' => 'a3637e59d766d333bec4bd117b89c282080a49a031c13a3c6792130c57f41f16',
        ],
        '1.5.0' => [
            'README.md' => '678d8c008a6323ea85dcf12240a7914d96a11896bcb5a95e10c27d1d06d8b663',
            'config.php' => 'a5b876730077b95453f5b3bb5c3ef2c22f8e1c68dea34cd025f4ed916ba12531',
            'lang/en.php' => '2eefcf1d24a4c23673bfb4d1d7269baff5e793f2b0ad8ce86949fc470b9bc766',
            'ruleset.json' => '43215ca9400fbcb42fbe27df7d9f7a1a9c41baf5403b1566c0763d3538a6f8c7',
        ],
        '1.4.0' => [
            'README.md' => '39277cc679e687490f7a0be7fcd1a028f500042f3350b281a2ca8d08a58a47f7',
            'config.php' => '39daab1d96c763baf202dda7f9335034c7decb1ffbda85acb241e8549ed87a77',
            'lang/en.php' => 'ee210dd7a5c09b488c69fe4dc9570996421dd9bc602e990871769f6e9d3d0b4b',
            'ruleset.json' => '49df32307a8548bb555c4a5c9cb23bc05f2e60f7f22741c301a5b289c7d86aa3',
        ],
        '1.3.0' => [
            'README.md' => '0fad62ad72eb0f5ff042b2f60effa81b819d9c4674fbbd4bd223774d7146881e',
            'config.php' => '474f4bc855f404fdc42e01a98b4af2470274a261f1e92c146da592f1ade645a8',
            'lang/en.php' => '86398f57cce1201d161cb80dc257b0587aa30e69581b1af87e67d001ca38d536',
            'ruleset.json' => '0fee67fa768fea2bb170f038823aa212a6012f8b831f676f72cbdeeac2906619',
        ],
        '1.2.0' => [
            'README.md' => '20d30a288f6307c13316adc5701c066e096dc76b7f8781f6899ff650dca598a0',
            'config.php' => '74d33e2a90b87234761123fa19f9a3cf6cfd6e59fb7cc8b9527059d2d36d3f33',
            'lang/en.php' => '22856aafc858de13328d5b87ba3557186f1c6d77b2e5cda7358141d0da07bd40',
            'ruleset.json' => 'c07d6a7e9ff6075d185c0b04893c5cc46844490fe0bed3c84a2b6a6c5aa8fdfc',
        ],
        '1.1.0' => [
            'README.md' => 'e7f5143275c8ddc80da9e6bc12a8834e09c324c1905eb107cb81c267863de51b',
            'config.php' => '726fbe12271c102f08cac3dc49f72da39cccb8bd392caf5b2e08ed31dd270778',
            'lang/en.php' => 'a4230f01b235c4ac1c73e1f8c113513e190c82bd6e2773ddae3fd06be3710b12',
            'ruleset.json' => '28da0fcfb48a36f46342f53686ff952d8ec160093783fde5515be39647838c66',
        ],
        '1.0.1' => [
            'README.md' => 'c7e7e7e281dd381b88a68f68a1aece6a5088ee72cd3abb9c13811caf1fb042f8',
            'config.php' => '402c324deefbd78a6f6e8e4217377259f8979a1e9db39f04df82d520fba92ba7',
            'lang/en.php' => '04b318ddc35afdddb2eaa7bcb9a31b20c92d52f19d9da71beb59847e72e39621',
            'ruleset.json' => '0ec4ec748e6f3d10b01e006b0201ded8e2956528294e809aa7bf44339ff2466f',
        ],
        '1.0.0' => [
            'README.md' => '70ab3121b543f52c40a1f832aa864e190ddce51d7fe0a6c14b8bd214600ad0c6',
            'config.php' => '402c324deefbd78a6f6e8e4217377259f8979a1e9db39f04df82d520fba92ba7',
            'lang/en.php' => '04b318ddc35afdddb2eaa7bcb9a31b20c92d52f19d9da71beb59847e72e39621',
            'ruleset.json' => '1397ab3170a109574f951b4f4868cd2197de5d32f750b9075499d18e3086bc64',
        ],
    ],
];
