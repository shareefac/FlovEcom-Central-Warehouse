<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Mapping\ItemSuggestions;
use CW\Mapping\SameItem;
use PHPUnit\Framework\TestCase;

/**
 * Whether an option and an item that share their details are one product (docs/decisions.md SX9; tracker CW-1333): real pairs of the stores
 * and CW, each of which the details alone (ItemSuggestions::sameDetails()) call the same, with the answer their names must give: `same`,
 * `near` (a person looks, a new item is the main answer) or `other` (nothing is held). Then what the answer says differs, how one item is
 * chosen of several, and when two options of one page are two products.
 */
final class SameItemTest extends TestCase
{
    /**
     * Names and cards as they are in CW on 24 Dec 2026 (of the page's other values, only those of a quantity).
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: list<array{0: string, 1: string, 2: int}>, 5: list<string|int|float|null>}> the answer,
     *   the option (its page's name, its own name, its brand, its attributes: name, value, 1 = the option's own choice), and the item (name, brand,
     *   strength, line, form, nicotine, flavour, size, puffs, pack)
     */
    private static function pairs(): array
    {
        return [
            // same: the same but for order, spelling, "20K" for 20000, empty words
            ['same', 'Pyne Pod Click 10k Prefilled Pod Kit', 'Pyne Pod Click 10k Prefilled Pod Kit - Cherry Ice', 'Pyne Pod',
                [['Flavour', 'Cherry Ice', 1], ['Nicotine Strength', '20mg', 0], ['Puff Count', '10000', 0], ['E-liquid Capacity', '12ml', 0]],
                ['Cherry Ice Pyne Pod 10K Click Prefilled Pod Kit', 'Pyne Pod', 20, 'pyne click 10000', 'pod_kit', null, 'cherry ice', 12, 10000, null]],
            ['same', 'Angel 20K Pods', 'Crown Edition Angel 20K Prefilled Pods', 'Vapes bars',
                [['Flavour', 'Crown Edition', 1], ['Nicotine Strength', '20mg', 0], ['Puff Count', '20000', 0], ['Pack Size', '2 Pack', 0]],
                ['Crown Edition Angel 20000 Prefilled Vape Pods', 'Vapes Bars', 20, 'angel 20000', 'prefilled_pod', null, 'crown', null, 20000, 2]],
            ['same', 'Lil\'Tropic Riot Squad BAR EDTN 10ml Nic Salt E Liquid', 'Lil\'Tropic Riot Squad BAR EDTN 10ml Nic Salt E Liquid - 5mg', 'Riot Squad',
                [['Strength', '5mg', 1]],
                ['Lil Tropic Nic Salt E-Liquid by Riot Bar Edition 10ml | 5mg', 'Riot Squad Nic Salts', 5, 'riot bar', 'nic_salt', 'salt', 'lil tropic', 10, null,
                null]],
            ['same', 'HorizonTech Falcon Coils - F1/F2/F3/M1/M2/M-Triple', 'HorizonTech Falcon Coils - F1/F2/F3/M1/M2/M-Triple - F1 0.2ohm', 'HorizonTech',
                [['Resistance', 'F1 0.2ohm', 1]],
                ['HorizonTech Falcon Coils - F1/F2/F3/M1/M2/M-Triple - F1 0.2ohm', 'HorizonTech', null, 'horizontech falcon coils 1 2 3', 'coil', null, 'm triple',
                null, null, null]],
            ['same', 'Innokin Prism S Replacement Coils (Endura T20S, EZ Watt)', 'Innokin Prism S Replacement Coils | 0.8 ohm', 'Innokin',
                [['Resistance', '0.8 ohm', 1], ['Pack Size', '5 Pack', 0]],
                ['Innokin Prism S Replacement Coils | 0.8 ohm', 'Innokin', null, 'innokin prism coils endura ez watt 20', 'coil', null, 'prism s coils', null, null,
                5]],
            ['same', 'Freemax Autopod50 2ml/4ml Replacement Pods', 'Freemax Autopod50 2ml/4ml Replacement Pods - 4ml - AX2 Mesh - 0.5ohm', 'FreeMax',
                [['Type', '4ml - AX2 Mesh - 0.5ohm', 1]],
                ['Freemax Autopod50 2ml/4ml Replacement Pods - 4ml - AX2 Mesh - 0.5ohm', 'FreeMax', null, 'freemax 2 50', 'refill_pod_cartridge', null, 'mesh', null,
                null, null]],
            ['same', 'Voopoo Uforce-X Tank', 'Voopoo Uforce-X Tank | Black', 'VooPoo', [['Colour', 'Black', 1], ['Tank Capacity', '2ml', 0]],
                ['Voopoo Uforce-X Tank | Black', 'VooPoo', null, 'voopoo uforce tank', 'tank', null, 'black', 2, null, null]],
            ['same', 'Innokin T18II Prism Tank', 'Innokin T18II Prism Tank - Black', 'Innokin', [['Colour', 'Black', 1]],
                ['Innokin T18II Prism Tank - Black', 'Innokin', null, 'innokin prism tank 18', 'tank', null, 'black', null, null, null]],
            ['same', '20mg Stripe Nicotine Pouches (20 Pouches)', 'Sugar Pine Nicotine Pouches by Stripe 20mg | Pack of 20', 'Stripe Nicotine Pouches',
                [['Pouch Flavours', 'Sugar Pine', 1], ['Pouch Strength', '20mg', 0]],
                ['Sugar Pine Nicotine Pouches by Stripe 20mg | Pack of 20', 'Stripe Nicotine Pouches', 20, 'stripe pouches', 'other', null, 'sugar pine', null, null,
                20]],
            ['same', 'Blood Orange, Citrus & Guava Nic Salt E liquid by Just Juice 10ml', 'Blood Orange, Citrus & Guava Nic Salt E liquid by Just Juice 10ml - 11mg',
                'Just Juice Nic Salt', [['Nicotine Strength', '11mg', 1], ['PG/VG', '50/50', 0], ['Bottle Size', '10ml', 0]],
                ['Blood Orange, Citrus & Guava Nic Salt E liquid by Just Juice 10ml - 11mg', 'Just Juice Nic Salt', 11, 'just juice', 'nic_salt', 'salt',
                'blood orange citrus guava', 10, null, null]],
            ['same', 'Killer Shortfill E-Liquid by Signature 50ml', 'Killer Shortfill E-Liquid by Signature 50ml', 'Signature',
                [['Nicotine Strength', '0% Nicotine Free', 0], ['PG/VG', '50/50', 0], ['Bottle Size', '60ml', 0]],
                ['Killer Shortfill E-Liquid by Signature 50ml', 'Signature', 0, 'signature', 'shortfill', 'shortfill', 'killer', 50, null, null]],
            ['same', 'Geek Vape Z Series Replacement Coils', 'Geek Vape Z Series Replacement Coils - Z 0.25ohm Mesh', 'Geek Vape',
                [['Resistance', 'Z 0.25ohm Mesh', 1], ['Pack Size', '5 Pack', 0]],
                ['Geek Vape Z Series Replacement Coils - Z 0.25ohm Mesh', 'Geek Vape', null, 'geek series coils', 'coil', null, 'z mesh', null, null, 5]],
            ['same', 'Elf Bar Mate P1 Prefilled E-Liquid Pods (Pack of 2)', 'Grape Elf Bar Mate P1 Prefilled E-Liquid Pods (Pack of 2)', 'Elf Bar',
                [['Flavour', 'Grape', 1], ['Nicotine Strength', '20mg', 0], ['Pack Size', '2 Pack', 0], ['Puff Count', '1000', 0], ['E-Liquid Capacity', '2ml', 0]],
                ['Grape Elf Bar Mate P1 Prefilled E-Liquid Pods (Pack of 2)', 'Elf Bar', 20, 'elf bar mate 1', 'prefilled_pod', null, 'grape', null, null, 2]],
            ['same', 'Hexus Go Vape Kit', 'Hexus Go Vape Kit - Black', 'Hexus',
                [['Colour', 'Black', 1], ['Battery Capacity', '1000mAh', 0], ['Tank Capacity', '12ml', 0]],
                ['Hexus Go Vape Kit - Black', 'Hexus', null, 'hexus go', 'kit', null, 'black', 12, null, null]],
            ['same', 'Zesty Pear Nicotine Pouches by Nordic Spirit', 'Zesty Pear Nordic Spirit Nicotine Pouches 6mg', 'Nordic Spirit Nicotine Pouches',
                [['Nicotine Strength', '6mg', 1], ['Nicotine Strength', '9mg ', 0]],
                ['Zesty Pear Nordic Spirit Nicotine Pouches 6mg', 'Nordic Spirit Nicotine Pouches', 6, 'zesty pear pouches nordic spirit', 'other', null,
                'zesty pear pouches', null, null, null]],
            // near: a word, a size or an ohm on one side only, or the same word said twice
            ['near', 'VooPoo PnP Pod Tank', 'VooPoo PnP Pod Tank - Silver', 'VooPoo', [['Colour', 'Silver', 1]],
                ['VooPoo PnP RTA Pod Tank - Silver', 'VooPoo', null, 'voopoo pnp rta tank', 'prefilled_pod', null, 'silver', null, null, null]],
            ['near', 'Uwell Caliburn G3 Pro Vape Pod Kit', 'Uwell Caliburn G3 Pro Vape Pod Kit | Emerald Green', 'Uwell',
                [['Colour', 'Emerald Green', 1], ['Tank Capacity', '2ml', 0], ['Battery Capacity', '1000mAh', 0]],
                ['Uwell Caliburn G3 Pro Koko Vape Kit | Emerald Green', 'Uwell', null, 'uwell caliburn pro koko 3', 'kit', null, 'emerald green', 2, null, null]],
            ['near', 'OXVA Nexlim Go Pod Vape Kit', 'Starry Blue OXVA Nexlim Go Pod Vape Kit', 'OXVA Brand',
                [['Colour', 'Starry Blue', 1], ['Battery Capacity', '1800mAh', 0], ['Tank Capacity', '2ml', 0]],
                ['Oxva NeXlim Vape Pod Kit | Starry Blue', 'OXVA Brand', null, 'oxva nexlim', 'pod_kit', null, 'starry blue', 2, null, null]],
            ['near', 'Voopoo Argus G2 Mini Vape Pod Kit', 'Voopoo Argus G2 Mini Vape Pod Kit | Aurora Blue', 'VooPoo',
                [['Colour', 'Aurora Blue', 1], ['Battery Capacity', '1200mAh', 0], ['Tank Capacity', '2ml', 0]],
                ['Voopoo Argus G2 Mini Vape Kit (2 Kits per Pack) | Aurora Blue', 'VooPoo', null, 'voopoo argus mini per 2', 'kit', null, 'aurora blue', 2, null,
                null]],
            ['near', 'Fizzy Cherry Nic Salt E-Liquid by IVG Intense 10ml', 'Fizzy Cherry Nic Salt E-Liquid by IVG Intense 10ml | 10mg', 'IVG Nic Salts',
                [['Nicotine Strength', '10mg', 1], ['Bottle Size', '10ml', 0], ['PG/VG', '50/50', 0]],
                ['Fizzy Cherry Nic Salt E-Liquid by IVG 10ml | 10mg', 'IVG Nic Salts', 10, 'ivg', 'nic_salt', 'salt', 'fizzy cherry', 10, null, null]],
            ['near', 'IVG Nic Salt 10ml', 'IVG Nic Salt 10ml - 10mg | Blackcurrant Strawberry Blueberry (L)', 'IVG Nic Salts',
                [['Nicotine Strength', '10mg', 1], ['Flavour', 'Blackcurrant Strawberry Blueberry (L)', 1]],
                ['IVG Nic Salt 10ml - 10mg | Blackcurrant Strawberry Blueberry (L) (Clearance stock)', 'IVG', 10, 'ivg', 'nic_salt', 'salt',
                'blackcurrant strawberry blueberry', 10, null, null]],
            ['near', 'SKE Crystal 4-in-1 Prefilled Pod Kit (Expired)', 'SKE Crystal 4-in-1 Prefilled Pod Kit (Expired) - Blue Edition(4 in 1)', 'SKE Crystal Bar',
                [['Flavour', 'Blue Edition(4 in 1)', 1], ['Battery Capacity', '950mAh', 0], ['Puff Count', '2400', 0], ['E-Liquid Capacity', '8ml', 0]],
                ['SKE Crystal 4-in-1 Prefilled Pod Kit - Blue Edition(4 in 1)', 'SKE Crystal Bar', null, 'ske crystal 1 4', 'pod_kit', null, 'blue', null, 2400, null]],
            ['near', 'Watermelon Ice Nic Salt E-Liquid by Riot Squad 10ml', 'Watermelon Ice Nic Salt E-Liquid by Riot Squad 10ml - 10mg', 'Riot Squad',
                [['Nicotine Strength', '10mg', 1], ['PG/VG', '50/50', 0], ['Bottle Size', '10ml', 0]],
                ['Watermelon Ice Nic Salt E-Liquid by Riot Squad Bar Edition 10ml - 10mg', 'Riot Squad', 10, 'riot squad bar', 'nic_salt', 'salt', 'watermelon ice', 10,
                null, null]],
            ['near', 'Vaporesso XROS Mini 16W Pod Kit', 'Vaporesso XROS Mini 16W Pod Kit - Aurora', 'Vaporesso', [['colour', 'Aurora', 1]],
                ['Vaporesso Xros Mini Kit | Aurora (0.8 Ohm Version) Kit', 'Vaporesso Vape Kits & Accessories', null, 'vaporesso xros mini', 'kit', null, 'aurora', 2,
                null, null]],
            ['near', 'SMOK Nord Replacement Coils - Regular | Ceramic | Mesh | Mesh-MTL',
                'SMOK Nord Replacement Coils - Regular | Ceramic | Mesh | Mesh-MTL - DC MTL 0.8ohm (5 Pack)', 'Smok', [['Resistance', 'DC MTL 0.8ohm (5 Pack)', 1]],
                ['SMOK Nord Replacement Coils - DC MTL 0.8 ohm (5 Pack)', 'Smok', null, 'smok nord coils regular ceramic mesh mtl', 'coil', null, 'dc', null, null, 5]],
            ['near', 'Smok V8 Baby Coils Pack of 5', 'Smok V8 Baby Coils Pack of 5 - Mesh 0.15 Ohm', 'Smok', [['Ohms', 'Mesh 0.15 Ohm', 1]],
                ['Smok TFV8 Baby Replacement Coils - (Pack of 5) - Mesh 0.15 ohm', 'Smok', null, 'smok baby coils 8', 'coil', null, 'mesh', null, null, 5]],
            ['near', 'Voopoo TPP X Pod Tank', 'Voopoo TPP X Pod Tank - Black', 'VooPoo', [['Colour', 'Black', 1]],
                ['Voopoo TPP Replacement Pod 5.5ml - Black', 'VooPoo', null, 'voopoo tpp', 'refill_pod_cartridge', null, 'black', 5.5, null, null]],
            ['near', 'Pablo Nicotine Pouches - Extra Strong (50mg)', 'Ice Cold Pablo Nicotine Pouches Extra Strong 30mg', 'Pablo Nicotine Pouches',
                [['Pouch Flavours', 'Ice Cold', 1], ['Nicotine Strength', '30mg', 0], ['Pack Size', '20 Pack', 0]],
                ['X Ice Cold Pablo Nicotine Pouches Extra Strong 30mg', 'Pablo Nicotine Pouches', 30, 'pablo pouches extra strong', 'other', null, 'ice cold', null,
                null, 20]],
            ['near', 'Killa Dry Nicotine Pouches 16mg/g', 'Banana Ice Killa Dry Nicotine Pouches 16mg/g', 'Killa Nicotine Pouches',
                [['Pouch Flavours', 'Banana Ice', 1], ['Pouch Strength', '9.6mg', 0], ['Nicotine Pouch Size', 'Slim', 0]],
                ['Banana ice Nicotine Pouches by Killa', 'Killa Nicotine Pouches', null, 'killa pouches', 'other', null, 'banana ice', null, null, null]],
            ['near', 'Riot Blck Edtn E-Liquid 50ml', 'Rich Black Grape by Riot Blck Edtn E-Liquid 50ml', 'Riot Squad',
                [['E-Liquid Flavour', 'Rich Black Grape', 1], ['Nicotine Strength', '0mg', 0], ['PG/VG', '30/70', 0], ['Bottle Size', '60ml', 0]],
                ['Riot Squad Black Edition - Rich Black Grape - 50ml', 'Riot Squad', 0, 'riot squad black', 'shortfill', 'shortfill', 'rich black grape', 50, null,
                null]],
            ['near', 'PIXL 8000 Prefilled Pod Kit', 'Sakura Raspberry (Valentines Edition) PIXL 8000 Prefilled Pod Kit', 'PIXL',
                [['Flavour', 'Sakura Raspberry (Valentines Edition)', 1], ['Nicotine Strength', '20mg', 0], ['Battery Capacity', '650 mAh', 0], ['Puff Count', '8000', 0]],
                ['Sakura Raspberry PIXL 8000 Prefilled Pod Kit', 'PIXL', 20, 'pixl 8000', 'pod_kit', null, 'sakura raspberry', null, 8000, null]],
            ['near', 'Hayati Pro Ultra Plus Pods', 'Hayati Pro Ultra Plus Pods - Strawberry Ice / Strawberry Raspberry Ice', 'Hayati',
                [['Flavour', 'Strawberry Ice / Strawberry Raspberry Ice', 1], ['Puff Count', '25000', 0], ['Nicotine Strength', '20mg', 0], ['E-Liquid Capacity', '22ml', 0]],
                ['Hayati Pro Ultra Plus Pods Strawberry Raspberry Ice', 'Hayati', 20, 'hayati pro ultra plus', 'prefilled_pod', null, 'strawberry raspberry ice', null,
                25000, null]],
            // other: an ohm, a model or a flavour of its own on both sides
            ['other', 'Smok Novo Replacements Pod', 'Smok Novo Replacements Pod - 1.2ohm - Meshed', 'Smok',
                [['Type', '1.2ohm - Meshed', 1], ['E-Liquid Capacity', '2ml', 0], ['PG/VG', '50/50', 0]],
                ['Smok Novo Replacements Pod - 0.8ohm - Meshed', 'Smok', null, 'smok novo replacements', 'refill_pod_cartridge', null, 'meshed', 2, null, null]],
            ['other', 'Voopoo PNP X Replacement Pod', 'Voopoo PNP X Replacement Pod - Stainless Steel - 5ml', 'VooPoo',
                [['Colour', 'Stainless Steel - 5ml', 1], ['Pack Size', '1 Pack', 0]],
                ['VooPoo PnP Pod Tank - Stainless Steel', 'VooPoo', null, 'voopoo pnp tank', 'prefilled_pod', null, 'stainless steel', null, null, null]],
            ['other', 'Voopoo PNP X Replacement Pod', 'Voopoo PNP X Replacement Pod - Blue - 5ml', 'VooPoo', [['Colour', 'Blue - 5ml', 1], ['Pack Size', '1 Pack', 0]],
                ['Voopoo TPP X Pod Tank - Blue', 'VooPoo', null, 'voopoo tpp tank', 'prefilled_pod', null, 'blue', null, null, null]],
            ['other', 'Voopoo PNP X Replacement Pod', 'Voopoo PNP X Replacement Pod - Rainbow - 5ml', 'VooPoo',
                [['Colour', 'Rainbow - 5ml', 1], ['Pack Size', '1 Pack', 0]],
                ['Voopoo TPP X Pod Tank - Rainbow', 'VooPoo', null, 'voopoo tpp tank', 'prefilled_pod', null, 'rainbow', null, null, null]],
            ['other', 'SMOK TFV12 Prince Coils - Q4 | M4 | X6 | T10 | RBA | MESH | STRIP | T10 Light | X2 | P-Tank Mesh', 'SMOK TFV12 Prince Coils - X6 0.17 ohm',
                'Smok', [['Resistance', 'X6 0.17 ohm', 1]],
                ['SMOK TFV12 Prince Coils - X2 0.4 ohm', 'Smok', null, 'smok prince coils rba mesh strip light tank 10 12 2 4 6', 'coil', null, 'prince coils', null,
                null, null]],
            ['other', 'Geek Vape Z Series Replacement Coils', 'Geek Vape Z Series Replacement Coils - Z 0.2ohm Mesh', 'Geek Vape',
                [['Resistance', 'Z 0.2ohm Mesh', 1], ['Pack Size', '5 Pack', 0]],
                ['Geek Vape Z Series Replacement Coils - Z 0.25ohm Mesh', 'Geek Vape', null, 'geek series coils', 'coil', null, 'z mesh', null, null, 5]],
            ['other', 'HorizonTech Falcon Coils - F1/F2/F3/M1/M2/M-Triple', 'HorizonTech Falcon Coils - F1/F2/F3/M1/M2/M-Triple - M-Triple 0.15ohm', 'HorizonTech',
                [['Resistance', 'M-Triple 0.15ohm', 1]],
                ['HorizonTech Falcon Coils - F1/F2/F3/M1/M2/M-Triple - F2 0.2ohm', 'HorizonTech', null, 'horizontech falcon coils 1 2 3', 'coil', null, 'm triple',
                null, null, null]],
            ['other', 'Uwell Caliburn G Pod Kit', 'Uwell Caliburn G Pod Kit - Black', 'Uwell', [['Colour', 'Black', 1], ['Tank Capacity', '2ml', 0]],
                ['Uwell Caliburn A3 Pod Kit - Black', 'Uwell', null, 'caliburn a3', 'pod_kit', null, 'black', 2, null, null]],
            ['other', 'Vaporesso Armour GS Vape Kit', 'Vaporesso Armour GS Vape Kit | Black', 'Vaporesso Vape Kits & Accessories',
                [['Colour', 'Black', 1], ['Tank Capacity', '2ml', 0]],
                ['Vaporesso Armour G Vape Kit | Black', 'Vaporesso Vape Kits & Accessories', null, 'vaporesso armour', 'kit', null, 'black', 2, null, null]],
            ['other', 'Oxva NeXlim Vape Pod Kit', 'Oxva NeXlim Vape Pod Kit | Dark Brown', 'OXVA Brand',
                [['Colour', 'Dark Brown', 1], ['Battery Capacity', '1500mAh', 0], ['Tank Capacity', '2ml', 0]],
                ['OXVA Xlim Go Vape Pod Kit | Dark Brown', 'OXVA Brand', null, 'oxva xlim go', 'pod_kit', null, 'dark brown', 2, null, null]],
            ['other', 'Professor Pep Nic Salt E-liquid by Strapped Reloaded 10ml', 'Professor Pep Nic Salt E-liquid by Strapped Reloaded 10ml | 5mg', 'Strapped Salts',
                [['Nicotine Strength', '5mg', 1], ['Bottle Size', '10ml', 0], ['PG/VG', '50/50', 0]],
                ['Professor Pep Nic Salt E-Liquid by Strapped Soda 10ml | 5mg', 'Strapped Salts', 5, 'strapped soda', 'nic_salt', 'salt', 'professor pep', 10, null,
                null]],
            ['other', 'Fresh Raspberry Mojito Nic Salt E-Liquid by Pod Salt Nexus 10ml', 'Fresh Raspberry Mojito Nic Salt E-Liquid by Blast Pod Salt Nexus 10ml - 10mg',
                'Pod Salt Nic Salts', [['Nicotine Strength', '10mg', 1], ['Bottle Size', '10ml', 0], ['PG/VG', '50/50', 0]],
                ['Sweet Strawberry Lemonade Nic Salt E-Liquid by Blast Pod Salt Nexus 10ml - 10mg', 'Pod Salt Nic Salts', 10, 'sweet strawberry lemonade nexus',
                'nic_salt', 'salt', 'blast', 10, null, null]],
            ['other', 'Ice N Berg Nic Salt E-Liquid by Doozy Seriously Salty 10ml', 'Ice N Berg Nic Salt E-Liquid by Doozy Seriously Salty 10ml | 10mg', 'Doozy Vape',
                [['Nicotine Strength', '10mg', 1], ['PG/VG', '50/50', 0], ['Bottle Size', '10ml', 0]],
                ['Ice N Berg Nic Salt E-Liquid by Doozy Seriously Soda 10ml - 10mg', 'Doozy Vape', 10, 'doozy seriously soda', 'nic_salt', 'salt', 'ice berg', 10, null,
                null]],
            ['other', 'Kingston E Liquid Get Fruity - Black Cherry & Raspberry - 100ml', 'Kingston E Liquid Get Fruity - Black Cherry & Raspberry - 100ml',
                'Kingston E-Liquids', [['PG/VG', '30/70', 0], ['Nicotine Strength', '0% Nicotine Free', 0], ['Bottle Size', '120ml', 0]],
                ['Black Cherry Raspberry 50/50 Shortfill E-Liquid by Kingston Pod Juice 100ml', 'Kingston E-Liquids', 0, 'kingston juice', 'shortfill', 'shortfill',
                'black cherry raspberry', 100, null, null]],
            ['other', 'Voopoo Argus Replacement Pod Cartridge', 'Voopoo Argus Replacement Pod Cartridge - 0.7ohm Top Fill | 2ml', 'VooPoo',
                [['Type', '0.7ohm Top Fill | 2ml', 1], ['Tank Capacity', '2ml', 0], ['Pack Size', '3 Pack', 0]],
                ['Voopoo Argus Replacement Pod Cartridge - 0.4ohm Top Fill | 3ml', 'VooPoo', null, 'voopoo argus cartridge', 'refill_pod_cartridge', null, 'top fill',
                null, null, 3]],
            ['other', 'HorizonTech Sakers Tank', 'HorizonTech Sakers Tank - Gun Metal', 'HorizonTech', [['Colour', 'Gun Metal', 1]],
                ['Hellvape Hellbeast Hybrid Vape Tank | Gun Metal', 'Hellvape', null, 'hellvape hellbeast hybrid tank', 'tank', null, 'gun metal', 2, null, null]],
            ['other', 'Voopoo Uforce-X Tank', 'Voopoo Uforce-X Tank | Black', 'VooPoo', [['Colour', 'Black', 1], ['Tank Capacity', '2ml', 0]],
                ['Hellvape Hellbeast Hybrid Vape Tank | Black', 'Hellvape', null, 'hellvape hellbeast hybrid tank', 'tank', null, 'black', 2, null, null]],
            ['other', 'Frosty Mint Nicotine Pouches by Nordic Spirit', 'Frosty Mint Nordic Spirit Nicotine Pouches 9mg', 'Nordic Spirit Nicotine Pouches',
                [['Pouch Strength', '9mg', 1], ['Pouch Strength', '11mg', 0], ['Pouch Strength', '6mg', 0]],
                ['Frosty Berry Nordic Spirit Nicotine Pouches 9mg', 'Nordic Spirit Nicotine Pouches', 9, 'frosty berry pouches nordic spirit', 'other', null,
                'frosty berry pouches', null, null, null]],
            ['other', 'Blueberry Ice Nicotine Pouches By NEAFS', 'Blueberry Ice NEAFS Nicotine Pouches 8mg', 'NEAFS Nicotine Pouches',
                [['Pouch Strength', '8mg', 1], ['Nicotine Strength', '12mg', 0], ['Nicotine Strength', '16mg', 0]],
                ['Mint Fusion NEAFS Nicotine Pouches 8mg', 'NEAFS Nicotine Pouches', 8, 'mint fusion pouches neafs', 'other', null, 'mint fusion pouches', null, null,
                null]],
        ];
    }

    /** @param list<array{0: string, 1: string, 2: int}> $attrs @return array<string, mixed> */
    private static function option(string $product, string $variant, string $brand, array $attrs = []): array
    {
        return ['product_title' => $product, 'variant_title' => $variant, 'brand' => $brand, 'barcodes' => null, 'attributes' => json_encode(['items' => array_map(
            static fn (array $a): array => ['name' => $a[0], 'value' => $a[1], 'is_variable' => $a[2]], $attrs)], JSON_THROW_ON_ERROR)];
    }

    /** @param list<string|int|float|null> $v @return array<string, mixed> */
    private static function item(array $v, int $id = 1): array
    {
        return ['id' => $id, 'code' => sprintf('CW-%06d', $id)] + array_combine(['name', 'brand', 'strength_mg', 'line', 'form', 'nic_type', 'flavour', 'volume_ml', 'puffs', 'pack_units'], $v);
    }

    /** @param array<string, mixed> $p @param array<string, mixed> $s @return array<string, mixed> */
    private static function compare(array $p, array $s): array
    {
        return SameItem::compare(SameItem::option($p, ItemSuggestions::card($p)), SameItem::item($s));
    }

    public function testRealPairsWithTheSameDetailsAreToldApartByTheirNames(): void
    {
        $seen = [];
        foreach (self::pairs() as [$look, $product, $variant, $brand, $attrs, $item]) {
            $p = self::option($product, $variant, $brand, $attrs);
            $s = self::item($item);
            self::assertTrue(ItemSuggestions::sameDetails(ItemSuggestions::card($p), $s), "the details alone say the same: {$variant} | {$item[0]}");
            $r = self::compare($p, $s);
            self::assertSame($look, $r['look'], "{$variant} | {$item[0]}: " . json_encode(SameItem::diff($r)));
            self::assertSame($look === SameItem::SAME, SameItem::diff($r) === [], "{$variant}: only a pair that is not the same has a difference to say");
            $seen[$look] = ($seen[$look] ?? 0) + 1;
        }
        foreach ([SameItem::SAME, SameItem::NEAR, SameItem::OTHER] as $look) {
            self::assertGreaterThanOrEqual(12, $seen[$look], $look);
        }
    }

    public function testWhatDiffersIsSaidInTheNamesOwnWords(): void
    {
        $item = static fn (string $name, string $flavour, ?string $line = null): array => self::item([$name, 'VooPoo', null, $line, 'prefilled_pod', null, $flavour, null, null, null]);
        $silver = self::option('VooPoo PnP Pod Tank', 'VooPoo PnP Pod Tank - Silver', 'VooPoo', [['Colour', 'Silver', 1]]);
        self::assertSame(['there' => ['RTA']], SameItem::diff(self::compare($silver, $item('VooPoo PnP RTA Pod Tank - Silver', 'silver', 'voopoo pnp rta tank'))));
        // an ohm both names say, as each writes it; words that stand together are said together
        $novo = self::option('Smok Novo Replacements Pod', 'Smok Novo Replacements Pod - 1.2ohm - Meshed', 'Smok', [['Type', '1.2ohm - Meshed', 1]]);
        self::assertSame(['values' => [['1.2ohm', '0.8ohm']]], SameItem::diff(self::compare($novo,
            self::item(['Smok Novo Replacements Pod - 0.8ohm - Meshed', 'Smok', null, 'smok novo replacements', 'refill_pod_cartridge', null, 'meshed', 2, null, null]))));
        $pixl = self::option('PIXL 8000 Prefilled Pod Kit', 'Sakura Raspberry (Valentines Edition) PIXL 8000 Prefilled Pod Kit', 'Pixl', [['Flavour', 'Sakura Raspberry', 1]]);
        $r = self::compare($pixl, self::item(['Sakura Raspberry PIXL 8000 Prefilled Pod Kit', 'Pixl', 20, 'pixl 8000', 'pod_kit', null, 'sakura raspberry', null, 8000, null]));
        self::assertSame([SameItem::NEAR, ['here' => ['Valentines Edition']]], [$r['look'], SameItem::diff($r)]);
        // a mix of flavours that says one of them twice
        $mix = self::option('Hayati Pro Ultra Plus Pods', 'Hayati Pro Ultra Plus Pods - Strawberry Ice / Strawberry Raspberry Ice', 'Hayati', [['Flavour', 'Strawberry Ice / Strawberry Raspberry Ice', 1]]);
        $r = self::compare($mix, self::item(['Hayati Pro Ultra Plus Pods Strawberry Raspberry Ice', 'Hayati', 20, 'hayati ultra', 'prefilled_pod', null, 'strawberry raspberry ice', null, null, null]));
        self::assertSame(SameItem::NEAR, $r['look']);
        self::assertSame(['twice_here'], array_keys(SameItem::diff($r)));
    }

    public function testWordsAndSizesThatSayNothingDoNotTellTwoProductsApart(): void
    {
        $s = static fn (string $name, ?int $mg = 20): array => self::item([$name, 'Elux', $mg, 'elux legend', 'nic_salt', 'salt', 'mr blue', 10, null, null]);
        $p = static fn (string $name): array => self::option($name, $name, 'Elux', [['Nicotine Strength', '20mg', 1]]);
        foreach ([
            ['Mr Blue Nic Salt E-Liquid by Elux Legend 10ml - 20mg', 'Elux Legend Mr. Blue Nic Salts 20mg', 'order, punctuation, a plural, 10ml of a nic salt'],
            ['Mr Blue Nic Salt E-Liquid by Elux Legend 10ml - 20mg', 'Elux Legend Mr Blue 2% Nicotine Salt Eliquid 10 ml', '2% is 20mg'],
            ['Elux Legend New Mr Blue Nic Salt 10ml 20mg', 'Elux Legend Mr Blue Nic Salt 10ml 20mg', '"new" says nothing'],
            ['Elux Legend Mr Blue Nic Salt 10ml', 'Elux Legend Mr Blue Nic Salt 10ml - 20mg', 'the strength is known from the option\'s own choice'],
        ] as [$here, $there, $why]) {
            self::assertSame(SameItem::SAME, self::compare($p($here), $s($there))['look'], $why);
        }
        // Two strengths both names say are two products, whatever else agrees.
        self::assertSame(SameItem::OTHER, self::compare($p('Elux Legend Mr Blue Nic Salt 10ml 20mg'), $s('Elux Legend Mr Blue Nic Salt 10ml 10mg', 10))['look']);
        // What a page says of every option ("Flavour Profile: Fruits") does not lend a word to the option's name.
        $page = self::option('Moreish Puff 100ml', 'Moreish Puff Mixed Berries 100ml', 'Moreish Puff', [['Flavour Profile', 'Candy, Fruits', 0]]);
        $fruits = self::item(['Moreish Puff Fruits Mixed Berries 100ml', 'Moreish Puff', null, 'moreish', 'shortfill', null, 'mixed berries', 100, null, null]);
        self::assertNotSame(SameItem::SAME, self::compare($page, $fruits)['look']);
    }

    public function testOfSeveralItemsTheSameComesFirstThenTheNearestAndAnotherProductIsLeftOut(): void
    {
        $p = self::option('VooPoo PnP Pod Tank', 'VooPoo PnP Pod Tank - Silver', 'VooPoo', [['Colour', 'Silver', 1]]);
        $item = static fn (int $id, string $name, string $line): array => self::item([$name, 'VooPoo', null, $line, 'prefilled_pod', null, 'silver', null, null, null], $id);
        $rows = [$item(7, 'Voopoo TPP Pod Tank - Silver', 'voopoo tpp tank'), $item(8, 'VooPoo PnP RTA Pod Tank - Silver', 'voopoo pnp rta tank'), $item(9, 'Voopoo PnP Pod Tank Silver', 'voopoo pnp tank')];
        $card = ItemSuggestions::card($p);
        foreach ($rows as $r) {
            self::assertTrue(ItemSuggestions::sameDetails($card, $r), (string) $r['name']);
        }
        $hits = ItemSuggestions::hits($p, $card, $rows);
        self::assertSame([[9, SameItem::SAME, []], [8, SameItem::NEAR, ['there' => ['RTA']]]], array_map(static fn (array $h): array => [$h['id'], $h['look'], $h['diff']], $hits));
        self::assertSame([], ItemSuggestions::hits($p, $card, [$rows[0]]), 'TPP is not PnP');
    }

    public function testTwoOptionsOfOnePageAreTwoProductsWhenAWordOrAValueOfTheirOwnDiffers(): void
    {
        $o = static function (string $variant): array {
            $p = self::option('VooPoo PnP Pod Tank', $variant, 'VooPoo');
            return SameItem::option($p, ItemSuggestions::card($p));
        };
        self::assertTrue(SameItem::apart($o('VooPoo PnP Pod Tank - Silver'), $o('VooPoo PnP RTA Pod Tank - Silver')), 'RTA');
        self::assertTrue(SameItem::apart($o('VooPoo PnP Pod Tank - Silver 0.8ohm'), $o('VooPoo PnP Pod Tank - Silver 0.3ohm')), 'an ohm');
        self::assertFalse(SameItem::apart($o('VooPoo PnP Pod Tank - Silver'), $o('PnP Pod Tank by VooPoo Silver')), 'one name written twice');
        self::assertFalse(SameItem::apart($o('VooPoo PnP Pod Tank - Silver'), $o('VooPoo PnP Pod Tank - Silver (Clearance stock)')), 'an option made again as clearance is not proof');
    }

    public function testAValueOneSideSaysTwiceAndAValueOnlyOneSideSaysAreNotMixedUp(): void
    {
        // the page's name lists its two ohms, the option says its own; the item has the option's: what differs is the 1.2ohm, not the 0.8ohm
        $novo = self::option('Smok Novo Replacements Pod 0.8ohm/1.2ohm', 'Smok Novo Replacements Pod 0.8ohm/1.2ohm - 0.8ohm - Meshed', 'Smok', [['Type', '0.8ohm - Meshed', 1]]);
        $item = self::item(['Smok Novo Replacements Pod - 0.8ohm - Meshed', 'Smok', null, 'smok novo replacements', 'refill_pod_cartridge', null, 'meshed', 2, null, null]);
        $r = self::compare($novo, $item);
        self::assertSame([SameItem::NEAR, ['values' => [['1.2ohm', null]]]], [$r['look'], SameItem::diff($r)]);
        $one = self::option('Smok Novo Replacements Pod', 'Smok Novo Replacements Pod - 0.8ohm - Meshed', 'Smok', [['Type', '0.8ohm - Meshed', 1]]);
        $r = self::compare($one, ['name' => 'Smok Novo Replacements Pod 0.8ohm/1.2ohm - 0.8ohm - Meshed'] + $item);
        self::assertSame([SameItem::NEAR, ['values' => [[null, '1.2ohm']]]], [$r['look'], SameItem::diff($r)]);
    }

    public function testStrengthAndCompliantSayNothing(): void
    {
        $p = self::option('Elux Legend Mr Blue Nic Salt 10ml', 'Elux Legend Mr Blue Nic Salt 10ml - Strength 20mg - TPD Compliant', 'Elux', [['Nicotine Strength', '20mg', 1]]);
        self::assertSame(SameItem::SAME, self::compare($p, self::item(['Elux Legend Mr Blue Nic Salt 10ml 20mg', 'Elux', 20, 'elux legend', 'nic_salt', 'salt', 'mr blue', 10, null, null]))['look']);
    }

    public function testOnlyTheStateOfTheStockIsSaidApart(): void
    {
        $name = 'SKE Crystal 4-in-1 Prefilled Pod Kit - Blue Edition(4 in 1)';
        $look = static function (string $here, string $there) use ($name): array {
            $p = self::option('SKE Crystal 4-in-1 Prefilled Pod Kit', trim("{$name} {$here}"), 'SKE Crystal Bar', [['Flavour', 'Blue Edition(4 in 1)', 1]]);
            $r = self::compare($p, self::item([trim("{$name} {$there}"), 'SKE Crystal Bar', null, 'ske crystal 1 4', 'pod_kit', null, 'blue', null, null, null]));
            return [$r['look'], $r['condition']];
        };
        foreach ([['(Expired)', ''], ['(Expired April 2023)', ''], ['(Expiring Aug 2025)', ''], ['(Clearance stock)', ''], ['(Expired 2-2025 )', ''], ['EXP 2025', '']] as [$here, $there]) {
            self::assertSame([SameItem::NEAR, true], $look($here, $there), "{$here} | {$there}");
        }
        // The ITEM says it (alone, or too): a new option of fresh stock is not the expired stock's.
        foreach ([['', '(Expired)'], ['', '(Expired 2025)'], ['', '(Clearance stock)'], ['(Expired)', '(Clearance)']] as [$here, $there]) {
            self::assertSame([SameItem::NEAR, false], $look($here, $there), "{$here} | {$there}");
        }
        foreach ([['(Expired) RTA', ''], ['', 'RTA'], ['', '(Limited Edition)'], ['', 'April'], ['(Clearance April)', ''], ['(Expired)', 'Mini'], ['(Expired) 5ml', '']] as [$here, $there]) {
            self::assertSame([SameItem::NEAR, false], $look($here, $there), "{$here} | {$there}");
        }
        self::assertSame([SameItem::SAME, false], $look('', ''), 'nothing differs');
        self::assertSame([SameItem::SAME, false], $look('(Expired)', '(Expired)'), 'both are the expired stock');
    }

    public function testAnAccentIsNotAnotherWordAndIsSaidAsWritten(): void
    {
        $silver = self::option('VooPoo PnP Pod Tank', 'VooPoo PnP Pod Tank - Silver', 'VooPoo', [['Colour', 'Silver', 1]]);
        $there = static fn (string $name): array => SameItem::diff(self::compare($silver, self::item([$name, 'VooPoo', null, 'voopoo pnp tank', 'prefilled_pod', null, 'silver', null, null, null])));
        self::assertSame(['there' => ['Crème Brûlée']], $there('VooPoo PnP Pod Tank Crème Brûlée - Silver'));
        self::assertSame(['there' => ["Cre\u{0300}me"]], $there("VooPoo PnP Pod Tank Cre\u{0300}me - Silver"), 'an accent sent as a sign of its own');
        self::assertSame(['there' => ['Вишня']], $there('VooPoo PnP Pod Tank Вишня - Silver'), 'a word in other letters is a word');
        self::assertSame(['there' => ['2']], $there('VooPoo PnP Pod Tank #2 - Silver'), 'a # is no decimal point');
        $salt = static fn (string $name): array => self::option($name, $name, 'Elux', [['Nicotine Strength', '20mg', 1]]);
        $item = static fn (string $name): array => self::item([$name, 'Elux', 20, 'elux legend', 'nic_salt', 'salt', null, 10, null, null]);
        foreach ([['Crème Brûlée', 'Creme Brulee'], ['Creme Brulee', "Cre\u{0300}me Bru\u{0302}le\u{0301}e"], ['Käse Weiß', 'KASE WEISS'], ['Вишня', 'вишня']] as [$a, $b]) {
            self::assertSame(SameItem::SAME, self::compare($salt("Elux Legend {$a} Nic Salt 10ml 20mg"), $item("{$b} Nic Salt by Elux Legend 10ml - 20mg"))['look'], "{$a} | {$b}");
        }
        self::assertSame(SameItem::OTHER, self::compare($salt('Elux Legend Вишня Nic Salt 10ml 20mg'), $item('Elux Legend Дыня Nic Salt 10ml 20mg'))['look'], 'two words in other letters');
    }

    /** Real options and items of 24 and 29 Dec 2026: an item whose name is the option's in other words, though its details do not say so, and pairs a name alone would mix up. */
    public function testAnItemIsFoundByTheNameInOtherWordsUnlessWhatIsKnownSaysAnotherProduct(): void
    {
        $lost = static fn (string $name, ?float $mg = null): array => [$name, 'Lost Mary', $mg, null, null, null, null, null, null, null];
        $prince = static fn (string $name, string $flavour): array => [$name, 'Smok', null, 'smok prince coils rba mesh strip light tank 10 12 2 4 6', 'coil', null, $flavour, null, null, null];
        $page = 'SMOK TFV12 Prince Coils - Q4 | M4 | X6 | T10 | RBA | MESH | STRIP | T10 Light | X2 | P-Tank Mesh';
        foreach ([
            // the item's range and kind are read otherwise on its card
            [true, 'Uwell Caliburn A3 Vape Pod Kit', 'Uwell Caliburn A3 Vape Pod Kit - Black', 'Uwell', [['Colour', 'Black', 1], ['Tank Capacity', '2ml', 0]],
                ['Uwell Caliburn A3 Pod Kit - Black', 'Uwell', null, 'caliburn a3', 'pod_kit', null, 'black', 2, null, null]],
            // the strength is on the item's card only
            [true, 'Al Fakher 30k Hypermax Prefilled Pods', 'Al Fakher 30k Hypermax Prefilled Pods - Berry Blue', 'Al Fakher', [['Flavour', 'Berry Blue', 1]],
                ['Berry Blue Al Fakher 30k Hypermax Prefilled Pods', 'Al Fakher', 20, 'al fakher hypermax 30000', 'prefilled_pod', null, 'berry blue', 2, 30000, null]],
            // the item has no kind, and one has no card at all
            [true, 'Elf Bar 4 in 1 Prefilled Pod Kit', 'Elf Bar 4 in 1 Prefilled Pod Kit - Berry Edition', 'Elf Bar', [['Flavour', 'Berry Edition', 1]],
                ['Berry Edition Elf Bar 4 in 1', 'Elf Bar', null, 'elf bar', null, null, 'berry', 2, null, null]],
            [true, 'Pablo Nicotine Pouches 6mg', 'Tropical Punch Pablo Nicotine Pouches 6mg', 'Pablo Nicotine Pouches', [['Pouch Flavours', 'Tropical Punch', 1]],
                ['Pablo Nicotine Pouches 6mg - Tropical Punch', 'Pablo Nicotine Pouches', null, null, null, null, null, null, null, null]],
            // a kit and its refills have one name but for "Kit" and "Refill"
            [false, 'Lost Mary BM6000 Pod Kit', 'Lost Mary BM6000 Pod Kit - H Bubba | 20mg', 'Lost Mary', [['Nicotine Strength', '20mg', 1], ['Flavour', 'H Bubba', 1]],
                $lost('H Bubba Lost Mary BM6000 Refill - 20mg', 20)],
            [true, 'Lost Mary BM6000 Pod Kit', 'Lost Mary BM6000 Pod Kit - H Bubba | 20mg', 'Lost Mary', [['Nicotine Strength', '20mg', 1], ['Flavour', 'H Bubba', 1]],
                $lost('H Bubba Lost Mary BM6000 Kit - 20mg')],
            // "Tobacco" is an empty word of a name, and a flavour
            [false, 'Hayati Pro Max Plus 6000', 'Hayati Pro Max Plus 6000 - 20mg | Choco', 'Hayati', [['Nicotine Strength', '20mg', 1], ['Flavour', 'Choco', 1]],
                ['Hayati Pro Max Plus 6K Prefilled Kit - Choco Tobacco - 20mg', 'Hayati', null, null, null, null, null, null, null, null]],
            // the items' ranges hold their page's whole list
            [false, $page, 'SMOK TFV12 Prince Coils - Mesh 0.15 ohm', 'Smok', [['Resistance', 'Mesh 0.15 ohm', 1]], $prince('SMOK TFV12 Prince Coils - Strip 0.15 ohm', 'strip')],
            [true, $page, 'SMOK TFV12 Prince Coils - Mesh 0.15 ohm', 'Smok', [['Resistance', 'Mesh 0.15 ohm', 1]], $prince('SMOK TFV12 Prince Coils 0.15 ohm Mesh', 'mesh')],
            // two brands of empty words
            [false, 'Banana Ice Nic Salt E-Liquid by Bar Vape 10ml', 'Banana Ice Nic Salt E-Liquid by Bar Vape 10ml | 10mg', 'Bar Vape', [['Nicotine Strength', '10mg', 1]],
                ['Banana Ice Nic Salt E-Liquid by Bar Salts 10ml - 10mg', 'Bar Salts', 10, 'bar', 'nic_salt', 'salt', 'banana ice', 10, null, null]],
            // as the shop sends it: the brand field holds the other brand's words too, the name does not
            [false, 'Banana Ice Nic Salt E-Liquid by Bar Vape 10ml', 'Banana Ice Nic Salt E-Liquid by Bar Vape 10ml | 10mg', 'Bar Vape Salts', [['Nicotine Strength', '10mg', 1]],
                ['Banana Ice Nic Salt E-Liquid by Bar Salts 10ml - 10mg', 'Bar Salts', 10, 'bar', 'nic_salt', 'salt', 'banana ice', 10, null, null]],
            // one maker under two brand fields, each the other's name
            [true, 'Banana Ice Nic Salt E-Liquid by My Salts 10ml', 'Banana Ice Nic Salt E-Liquid by My Salts 10ml | 10mg', 'MY E-Liquids', [['Nicotine Strength', '10mg', 1]],
                ['Banana Ice Nic Salt E-Liquid by My E Liquids 10ml - 10mg', 'My Salts', 10, 'my', 'nic_salt', 'salt', 'banana ice', 10, null, null]],
            // nearly the same is not the name
            [false, 'VooPoo PnP Pod Tank', 'VooPoo PnP Pod Tank - Silver', 'VooPoo', [['Colour', 'Silver', 1]],
                ['VooPoo PnP RTA Pod Tank - Silver', 'VooPoo', null, 'voopoo pnp rta tank', 'prefilled_pod', null, 'silver', null, null, null]],
        ] as [$found, $product, $variant, $brand, $attrs, $item]) {
            $p = self::option($product, $variant, $brand, $attrs);
            $card = ItemSuggestions::card($p);
            self::assertSame($found ? [['id' => 7, 'code' => 'CW-000007', 'name' => $item[0]]] : [], ItemSuggestions::named($p, $card, [self::item($item, 7)]), "{$variant} | {$item[0]}");
        }
    }

    public function testWhatAPairOfNamesIsAskedFor(): void
    {
        $words = static function (string $product, string $variant, string $brand, array $attrs = []): array {
            $p = self::option($product, $variant, $brand, $attrs);
            return ItemSuggestions::lookWords($p, ItemSuggestions::card($p));
        };
        self::assertSame(['calibu', 'bla', 'uwe'], $words('Uwell Caliburn A3 Vape Pod Kit', 'Uwell Caliburn A3 Vape Pod Kit - Black', 'Uwell', [['Colour', 'Black', 1]]),
            'the longest first, without their last letters; no empty word, no number');
        self::assertSame(['voop', 'spa', 'tan'], $words('VooPoo Tank', 'VooPoo Tank - Space Gray Edition', 'VooPoo'), 'a word people spell in two ways (gray, EDTN) is not asked for');
        self::assertSame([], $words('Vape Pod Kit 10ml', 'Vape Pod Kit 10ml - 20mg', ''), 'nothing to look for');
        self::assertCount(12, $words('', 'Alphaaa Bravooo Charlie Deltaaa Echoooo Foxtrot Golfooo Hotelll Indiaaa Juliett Kiloooo Limaaaa Mikeeee Novembe', ''));
    }
}
