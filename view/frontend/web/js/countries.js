/**
 * Countries for the phone picker: ISO code and dial code; flags come from the ISO code (emoji) and
 * names from the browser's own region names in the store's language.
 */
define([], function () {
    'use strict';

    var RAW = 'AF:93,AL:355,DZ:213,AS:1,AD:376,AO:244,AI:1,AG:1,AR:54,AM:374,AW:297,AU:61,AT:43,AZ:994,BS:1,BH:973,'
        + 'BD:880,BB:1,BY:375,BE:32,BZ:501,BJ:229,BM:1,BT:975,BO:591,BA:387,BW:267,BR:55,IO:246,VG:1,BN:673,BG:359,'
        + 'BF:226,BI:257,KH:855,CM:237,CA:1,CV:238,KY:1,CF:236,TD:235,CL:56,CN:86,CO:57,KM:269,CK:682,CR:506,HR:385,'
        + 'CU:53,CW:599,CY:357,CZ:420,CD:243,DK:45,DJ:253,DM:1,DO:1,EC:593,EG:20,SV:503,GQ:240,ER:291,EE:372,SZ:268,'
        + 'ET:251,FK:500,FO:298,FJ:679,FI:358,FR:33,GF:594,PF:689,GA:241,GM:220,GE:995,DE:49,GH:233,GI:350,GR:30,'
        + 'GL:299,GD:1,GP:590,GU:1,GT:502,GN:224,GW:245,GY:592,HT:509,HN:504,HK:852,HU:36,IS:354,IN:91,ID:62,IR:98,'
        + 'IQ:964,IE:353,IL:972,IT:39,CI:225,JM:1,JP:81,JO:962,KZ:7,KE:254,KI:686,XK:383,KW:965,KG:996,LA:856,LV:371,'
        + 'LB:961,LS:266,LR:231,LY:218,LI:423,LT:370,LU:352,MO:853,MG:261,MW:265,MY:60,MV:960,ML:223,MT:356,MH:692,'
        + 'MQ:596,MR:222,MU:230,YT:262,MX:52,FM:691,MD:373,MC:377,MN:976,ME:382,MS:1,MA:212,MZ:258,MM:95,NA:264,'
        + 'NR:674,NP:977,NL:31,NC:687,NZ:64,NI:505,NE:227,NG:234,NU:683,KP:850,MK:389,MP:1,NO:47,OM:968,PK:92,PW:680,'
        + 'PS:970,PA:507,PG:675,PY:595,PE:51,PH:63,PL:48,PT:351,PR:1,QA:974,CG:242,RE:262,RO:40,RU:7,RW:250,WS:685,'
        + 'SM:378,ST:239,SA:966,SN:221,RS:381,SC:248,SL:232,SG:65,SX:1,SK:421,SI:386,SB:677,SO:252,ZA:27,KR:82,SS:211,'
        + 'ES:34,LK:94,KN:1,LC:1,VC:1,SD:249,SR:597,SE:46,CH:41,SY:963,TW:886,TJ:992,TZ:255,TH:66,TL:670,TG:228,TK:690,'
        + 'TO:676,TT:1,TN:216,TR:90,TM:993,TC:1,TV:688,UG:256,UA:380,AE:971,GB:44,US:1,UY:598,UZ:998,VU:678,VA:39,'
        + 'VE:58,VN:84,YE:967,ZM:260,ZW:263';

    // Shown first in the list, and win when several countries share a dial code.
    var POPULAR = ['SA', 'AE', 'KW', 'BH', 'QA', 'OM', 'EG', 'JO'],
        PREFER = {1: 'US', 7: 'RU', 39: 'IT', 44: 'GB', 47: 'NO', 61: 'AU', 262: 'RE', 590: 'GP', 599: 'CW', 358: 'FI'},
        ALL = RAW.split(',').map(function (pair) {
            var parts = pair.split(':');

            return {iso: parts[0], dial: parts[1]};
        });

    function flag(iso) {
        return String.fromCodePoint.apply(null, iso.split('').map(function (c) {
            return 0x1F1E6 + c.charCodeAt(0) - 65;
        }));
    }

    function find(iso) {
        var i;

        for (i = 0; i < ALL.length; i++) {
            if (ALL[i].iso === iso) {
                return ALL[i];
            }
        }

        return null;
    }

    return {
        flag: flag,
        find: find,

        /**
         * @param {String} locale e.g. "ar" or "en"
         * @returns {Array} {iso, dial, name, flag}, popular countries first, then by name
         */
        list: function (locale) {
            var names = null;

            try {
                names = new Intl.DisplayNames([locale || 'en', 'en'], {type: 'region'});
            } catch (e) {
                names = null;
            }

            return ALL.map(function (c) {
                var name = c.iso;

                try {
                    name = (names && names.of(c.iso)) || c.iso;
                } catch (e) {
                    name = c.iso;
                }

                return {iso: c.iso, dial: c.dial, name: name, flag: flag(c.iso)};
            }).sort(function (a, b) {
                var pa = POPULAR.indexOf(a.iso), pb = POPULAR.indexOf(b.iso);

                if (pa !== -1 || pb !== -1) {
                    return (pa === -1 ? 99 : pa) - (pb === -1 ? 99 : pb);
                }

                return a.name.localeCompare(b.name, locale || 'en');
            });
        },

        /**
         * Longest dial-code match at the start of an international number.
         *
         * @param {String} digits digits after the + (or 00)
         * @returns {{country: Object, rest: String}|null}
         */
        fromDigits: function (digits) {
            var len, code, hits, pick;

            for (len = 3; len >= 1; len--) {
                code = digits.slice(0, len);
                hits = ALL.filter(function (c) {
                    return c.dial === code;
                });

                if (hits.length) {
                    pick = hits.filter(function (c) {
                        return POPULAR.indexOf(c.iso) !== -1;
                    })[0] || hits.filter(function (c) {
                        return PREFER[code] === c.iso;
                    })[0] || hits[0];

                    return {country: pick, rest: digits.slice(len)};
                }
            }

            return null;
        }
    };
});
