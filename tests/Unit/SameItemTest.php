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

    // ---- The last round (the outside review of 29 Dec 2026). "Real" pairs are options and items as they are in the stores and in CW; the others are the
    // review's own. ----

    /**
     * The answer for each pair (a row as pairs() has them), and, where a row says it (6th), whether the job finds the item by its name in other words.
     *
     * @param list<array{0: string, 1: string, 2: string, 3: string, 4: list<array{0: string, 1: string, 2: int}>, 5: list<string|int|float|null>, 6?: bool}> $rows
     */
    private static function assertLooks(array $rows): void
    {
        $said = $want = [];
        foreach ($rows as $i => $row) {
            [$look, $product, $variant, $brand, $attrs, $item] = $row;
            $p = self::option($product, $variant, $brand, $attrs);
            $s = self::item($item, 7);
            // (numbered: two items of one name are two cases)
            $label = ($i + 1) . ". {$variant} | {$item[0]}";
            $want[$label] = [$look] + (isset($row[6]) ? [1 => $row[6]] : []);
            $said[$label] = [self::compare($p, $s)['look']] + (isset($row[6]) ? [1 => ItemSuggestions::named($p, ItemSuggestions::card($p), [$s]) !== []] : []);
        }
        self::assertCount(count($rows), $said);
        self::assertSame($want, $said);
    }

    public function testTheOptionsOwnChoiceOfAQuantityIsItsValueWhateverItsPageOrItsNameLists(): void
    {
        $novo = static fn (string $name, ?string $flavour = null): array => [$name, 'Smok', null, 'smok novo', 'refill_pod_cartridge', null, $flavour, null, null, null];
        $isub = ['Innokin iSub Coils 5 Pack, 0.2 - 2 ohm Resistance', 'Innokin iSub Coils 5 Pack, 0.2 - 2 ohm Resistance - 0.2 Ohm', 'Innokin', [['Ohms', '0.2 Ohm', 1]]];
        $x = ['Voopoo PNP X Replacement Pod', 'Voopoo PNP X Replacement Pod - Black - 2ml', 'VooPoo', [['Colour', 'Black - 2ml', 1], ['Colour', 'Black - 5ml', 0]]];
        self::assertLooks([
            // the choice is a bare number in a field of ohms; the page's other values are not this option's
            ['other', 'Smok Novo Replacement Pod', 'Smok Novo Replacement Pod', 'Smok', [['Resistance', '1.2', 1], ['Resistance', '0.8ohm', 0]], $novo('Smok Novo Replacement Pod - 0.8ohm'), false],
            ['same', 'Smok Novo Replacement Pod', 'Smok Novo Replacement Pod', 'Smok', [['Resistance', '1.2', 1], ['Resistance', '0.8ohm', 0]], $novo('Smok Novo Replacement Pod - 1.2ohm'), true],
            // the name lists both, the choice says which
            ['other', 'Smok Novo 0.8ohm/1.2ohm - Meshed', 'Smok Novo 0.8ohm/1.2ohm - Meshed', 'Smok', [['Resistance', '1.2ohm', 1]], $novo('Smok Novo 0.8ohm/1.2ohm - 0.8ohm - Meshed', 'meshed'), false],
            // the same own value: that the two names list others beside it proves nothing
            ['same', 'Smok Novo Pod 0.8ohm/1.2ohm', 'Smok Novo Pod 0.8ohm/1.2ohm - 0.8ohm', 'Smok', [['Resistance', '0.8ohm', 1]], $novo('Smok Novo Pod 0.8ohm/1.0ohm - 0.8ohm'), true],
            // real: the page's name lists its ohms, the item says its own
            ['other', 'Aspire Odan Coils |3 pack 0.2/0.3/0.18 Ω', 'Aspire Odan Coils |3 pack 0.2/0.3/0.18 Ω - 0.3 Ohm', 'Aspire', [['Ohm', '0.3 Ohm', 1]],
                ['Aspire Odan Replacement Coils - 0.18ohm', 'Aspire', null, null, 'coil', null, null, null, null, null], false],
            ['other', ...$isub, ['Innokin iSub Coils - 2.0 ohm', 'Innokin', null, null, 'coil', null, null, null, null, null], false],
            // real: the last size of the item's name is its own; the item of the option's size is still found
            ['other', ...$x, ['Voopoo PNP X Replacement Pod 2ml - Black - 5ml', 'VooPoo', null, 'voopoo pnp', 'refill_pod_cartridge', null, 'black', null, null, null], false],
            ['same', ...$x, ['Voopoo PNP X Replacement Pod 2ml - Black - 2ml', 'VooPoo', null, 'voopoo pnp', 'refill_pod_cartridge', null, 'black', 2, null, null], true],
        ]);
    }

    public function testTheLastValueOfAnItemsNameIsItsOwnUnlessItOnlyEndsAList(): void
    {
        $salt = ['Blueberry Nic Salt by Elux 10ml', 'Blueberry Nic Salt by Elux 10ml - 10mg', 'Elux', [['Nicotine Strength', '10mg', 1]]];
        $elux = static fn (string $name): array => [$name, 'Elux', 10, 'elux', 'nic_salt', 'salt', 'blueberry', 10, null, null];
        $novo = ['Smok Novo 2 Pods', 'Smok Novo 2 Pods - 0.8ohm', 'Smok', [['Resistance', '0.8ohm', 1]]];
        $smok = static fn (string $name): array => [$name, 'Smok', null, 'smok novo 2', 'refill_pod_cartridge', null, null, null, null, null];
        $rgc = ['Smok Fetch Pro Pod (2ml/4ml)', 'Smok Fetch Pro Pod (2ml/4ml) - RGC Pod (4ml)', 'Smok', [['Type', 'RGC Pod (4ml)', 1], ['Type', 'RGC Pod (2ml)', 0]]];
        $fetch = static fn (string $name): array => [$name, 'Smok', null, 'smok fetch pro', 'prefilled_pod', null, 'rgc', null, null, null];
        self::assertLooks([
            // its own value first, the page's list after it: nobody knows which is its own, a person looks (it was "10mg here, 20mg there", another product)
            ['near', ...$salt, $elux('10mg Blueberry Nic Salt by Elux 10ml (10mg/20mg)'), false],
            ['near', ...$novo, $smok('0.8ohm Smok Novo 2 Pods (0.8ohm/1.0ohm)'), false],
            ['near', ...$novo, $smok('0.8ohm Smok Novo 2 Pods 0.8 & 1.0 ohm'), false],
            // the list first, its own value last (that only the item lists a 20mg is a doubt, as before)
            ['near', ...$salt, $elux('Blueberry Nic Salt by Elux 10ml (10mg/20mg) - 10mg'), false],
            ['other', ...$salt, $elux('Blueberry Nic Salt by Elux 10ml (10mg/20mg) - 20mg'), false],
            ['other', ...$novo, $smok('Smok Novo 2 Pods 0.8ohm/1.0ohm - 1.0ohm'), false],
            // real: its own value last, in brackets
            ['same', ...$rgc, $fetch('Smok Fetch Pro Pod (2ml/4ml) - RGC Pod (4ml)'), true],
            ['other', ...$rgc, $fetch('Smok Fetch Pro Pod (2ml/4ml) - RGC Pod (2ml)'), false],
        ]);
    }

    public function testAWordThatStandsOnlyInTheCardsRangeIsNotAgreementWhenEachNameHasItsOwn(): void
    {
        $cl = ['SKE Crystal CL6000 Prefilled Pod', 'SKE Crystal CL6000 Prefilled Pod - Cherry Ice', 'Crystal Bar', [['Flavour', 'Cherry Ice', 1]]];
        self::assertLooks([
            ['other', 'SMOK RPM40 Standard & Nord Pods', 'SMOK RPM40 Standard Pod 2ml - Black', 'Smok', [['Colour', 'Black', 1]],
                ['SMOK RPM40 Nord Pod 2ml - Black', 'Smok', null, 'smok rpm standard nord 40', 'refill_pod_cartridge', null, 'black', 2, null, null], false],
            // real: "Crystal" stands on the card of the "SKE Bar 6k", which has "Bar"; the CL6000's own item is still found
            ['other', ...$cl, ['Cherry Ice SKE Bar 6k Prefilled Pod', 'SKE Crystal Bar', null, 'ske bar 6000', 'prefilled_pod', null, 'cherry ice', null, 6000, null], false],
            ['same', ...$cl, ['Cherry Ice SKE Crystal CL6000 Prefilled Pods', 'SKE Crystal Bar', 20, 'ske crystal 6000', 'prefilled_pod', null, 'cherry ice', 2, 6000, null], true],
            // real: on one side only it is agreement, as before ("Reload" stands in the page's name)
            ['same', 'IVG 2400 4-in-1 Reload Pods', 'IVG 2400 Apple Edition Pods', 'IVG', [['Flavour', 'Apple Edition', 1], ['Pack Size', '4 Pack', 0], ['Tank Capacity', '2ml', 0]],
                ['Apple Edition IVG 2400 Reload Pods', 'IVG', 20, 'ivg reload 2400', 'prefilled_pod', null, 'apple', 2, null, 4], true],
        ]);
    }

    public function testAModelsNumbersAndLettersAreComparedAsTheyAre(): void
    {
        $kit = static fn (string $name, string $brand, string $line): array => [$name, $brand, null, $line, 'pod_kit', null, 'black', null, null, null];
        $maker = 'Vaporesso Vape Kits & Accessories';
        $luxe = ['Vaporesso Luxe X Pod Vape', 'Vaporesso Luxe X Pod Vape - Black', $maker, [['Colour', 'Black', 1]]];
        self::assertLooks([
            // "RPM2S" is not a plural of "RPM2", a letter more at the end is another model
            ['other', 'SMOK RPM2S Pod Kit', 'SMOK RPM2S Pod Kit - Black', 'Smok', [['Colour', 'Black', 1]], $kit('SMOK RPM2 Pod Kit - Black', 'Smok', 'smok rpm 2'), false],
            ['other', 'Vaporesso LuxeXR Pod Kit', 'Vaporesso LuxeXR Pod Kit - Black', 'Vaporesso', [['Colour', 'Black', 1]], $kit('Vaporesso LuxeX Pod Kit - Black', 'Vaporesso', 'vaporesso luxex'), false],
            ['other', 'Vaporesso Luxe XR Pod Kit', 'Vaporesso Luxe XR Pod Kit - Black', 'Vaporesso', [['Colour', 'Black', 1]], $kit('Vaporesso Luxe X Pod Kit - Black', 'Vaporesso', 'vaporesso luxe'), false],
            // real
            ['other', ...$luxe, ['Vaporesso Luxe XR Max Vape Kit | Black', $maker, null, 'vaporesso luxe xr max', 'kit', null, 'black', 2, null, null], false],
            ['same', ...$luxe, ['Vaporesso Luxe X Pod Vape - Black', $maker, null, 'vaporesso luxe', 'prefilled_pod', null, 'black', null, null, null], true],
            // real: typing slips of a flavour are still one word: a letter in the middle, a word written as two
            ['same', 'Bubblegum Nic salt 10ml by Riot Squad', 'Bubblegum Nic salt 10ml by Riot Squad - 10mg', 'Riot Squad', [['Strength', '10mg', 1]],
                ['Bubblegun Nic Salt E-liquid by Riot Squad 10ml - 10mg', 'Riot Squad', 10, 'riot squad', 'nic_salt', 'salt', 'bubblegun', 10, null, null], true],
            ['same', 'Elf Bar ELFX Ultra Pod Vape Kit', 'Elf Bar ELFX Ultra Pod Vape Kit - Grey Line', 'Elf Bar', [['colour', 'Grey Line', 1]],
                ['Elf Bar Elfx Ultra Vape Pod Kit | Greyline', 'Elf Bar', null, 'elf bar elfx ultra', 'pod_kit', null, 'greyline', 2, null, null], true],
            // the last letter twice is a slip, and so is a plural
            ['same', 'Cloud Ice Lost Mary Pro Max Prefilled Kit', 'Cloud Ice Lost Mary Pro Max Prefilled Kit', 'Lost Mary', [],
                ['Cloudd Ice Lost Mary Pro Max Prefilled Kit', 'Lost Mary', null, 'lost mary pro max', 'pod_kit', null, 'cloudd ice', null, null, null], true],
        ]);
    }

    public function testADisposableIsNotTheRefillableKitOfItsRange(): void
    {
        $bm = static fn (string $name, string $form = 'pod_kit'): array => [$name, 'Lost Mary', null, 'lost mary 600', $form, null, 'cherry ice', 2, null, null];
        $page = ['Lost Mary BM600 Prefilled Pod Kit', 'Lost Mary BM600 Prefilled Pod Kit - Cherry Ice', 'Lost Mary', [['Flavour', 'Cherry Ice', 1]]];
        self::assertLooks([
            // real (the shop's link stands on this item, so a person looks: it is no proof)
            ['near', ...$page, $bm('Cherry Ice Lost Mary BM600 Disposable Vape'), false],
            ['near', 'Lost Mary BM600 Disposable Vape', 'Lost Mary BM600 Disposable Vape - Cherry Ice', 'Lost Mary', [['Flavour', 'Cherry Ice', 1]], $bm('Cherry Ice Lost Mary BM600 Pod Kit'), false],
            ['same', ...$page, $bm('Cherry Ice Lost Mary BM600 Prefilled Kit'), true],
            // real: many a kit's card says disposable; its name says kit
            ['same', 'IVG 2400 Kit', 'Watermelon Edition | IVG 2400 Kit20mg', 'IVG', [['Flavour', 'Watermelon Edition', 1], ['Puff Count', '2400', 0]],
                ['Watermelon Edition | IVG 2400 Kit20mg', 'IVG', 20, 'ivg 2400', 'disposable', null, 'watermelon', null, 2400, null], true],
            // real: a name with both words says neither
            ['same', 'OXVA OXBAR RRD Refillable Rechargeable Disposable Vape Kit', 'OXVA Oxbar RRD Refillable Disposable Vape Kit - Black', 'OXVA Brand', [['Colour', 'Black', 1]],
                ['OXVA Oxbar RRD Refillable Disposable Vape Kit - Black', 'OXVA Brand', null, 'oxva oxbar rrd rechargeable', 'kit', null, 'black', 2, null, null], true],
        ]);
        $r = self::compare(self::option(...$page), self::item($bm('Cherry Ice Lost Mary BM600 Disposable Vape')));
        self::assertSame(['values' => [['pod kit', 'disposable']]], SameItem::diff($r), 'and it is said');
    }

    public function testALabelledMixIsComparedByItsVegetablePart(): void
    {
        $e = static fn (string $mix): array => ["Strawberry E-liquid 10ml by Vampire Vape {$mix} 6mg", 'Vampire Vape', 6, 'vampire', 'e_liquid', 'freebase', 'strawberry', 10, null, null];
        $p = static fn (string $mix): array => ['Strawberry E-liquid 10ml by Vampire Vape', "Strawberry E-liquid 10ml by Vampire Vape {$mix} 6mg", 'Vampire Vape', [['Flavour', 'Strawberry', 1]]];
        self::assertLooks([
            ['other', ...$p('70VG/30PG'), $e('30VG/70PG'), false],
            ['other', ...$p('30PG/70VG'), $e('70PG/30VG'), false],
            ['same', ...$p('70VG/30PG'), $e('30PG/70VG'), true],
            ['same', ...$p('70VG/30PG'), $e('70% VG'), true],
            // without the letters nobody knows which is which: the larger half, as before
            ['same', ...$p('70VG/30PG'), $e('70/30'), true],
            ['same', ...$p('30/70'), $e('70/30'), true],
            ['other', ...$p('70VG/30PG'), $e('50/50'), false],
            // the letters after the two numbers, or before each: a number gets its own letters (30VG was read in the first one)
            ['same', ...$p('70/30 VG/PG'), $e('70VG/30PG'), true],
            ['same', ...$p('70VG/30PG'), $e('30/70 PG/VG'), true],
            ['same', ...$p('VG 70 PG 30'), $e('70VG/30PG'), true],
            ['same', ...$p('VG: 70% PG: 30%'), $e('70/30 (VG/PG)'), true],
            ['same', ...$p('PG/VG: 30/70'), $e('70/30'), true],
            ['other', ...$p('70/30 PG/VG'), $e('70VG/30PG'), false],
            ['other', ...$p('VG 70 PG 30'), $e('PG 70 VG 30'), false],
            // real
            ['same', 'Nic Nic Nicotine Shots - 15mg/ml - 70VG/30PG', 'Nic Nic Nicotine Shots - 15mg/ml - 70VG/30PG', 'Nic Nic', [['Bottle Size', '10ml', 0]],
                ['Nic Nic Nicotine Shots - 15mg/ml - 70VG/30PG', 'Nic Nic', 15, null, 'nic_shot', 'nic_shot', null, null, null, null], true],
        ]);
    }

    public function testAStrengthPerGramIsNotOnePerPouch(): void
    {
        $p = static fn (string $mg): array => ['Killa Dry Nicotine Pouches', "Killa Dry Banana Ice {$mg}", 'Killa', [['Flavour', 'Banana Ice', 1]]];
        $s = static fn (string $mg): array => ["Killa Dry Banana Ice {$mg}", 'Killa', null, 'killa dry', 'other', null, 'banana ice', null, null, null];
        self::assertLooks([
            ['near', ...$p('16mg/g'), $s('16mg/pouch'), false],
            ['near', ...$p('16mg per pouch'), $s('16 MG/G'), false],
            ['same', ...$p('16mg/g'), $s('16MG/G'), true],
            ['same', ...$p('16mg/g'), $s('16mg'), true],
            ['other', ...$p('16mg/g'), $s('8mg/g'), false],
            // real
            ['same', 'Cola Lime Nicotine Pouches by Klint 16MG/G', 'Cola Lime Nicotine Pouches by Klint 16MG/G', 'Klint Nicotine Pouches', [['Pouch Strength', '11.2mg', 0]],
                ['Cola Lime Nicotine Pouches by Klint 16MG/G', 'Klint Nicotine Pouches', null, null, 'other', null, null, null, null, null], true],
        ]);
        self::assertSame(['values' => [['16mg/g', '16mg/pouch']]], SameItem::diff(self::compare(self::option(...$p('16mg/g')), self::item($s('16mg/pouch')))), 'and it is said');
    }

    public function testTheNameInOtherWordsStopsAtTwoBrandsTwoFlavoursAndAModelThePageSays(): void
    {
        $salt = static fn (string $name, string $brand, ?string $flavour, ?string $line = null): array => [$name, $brand, 20, $line, 'nic_salt', 'salt', $flavour, 10, null, null];
        self::assertLooks([
            // the names say no brand, the cards say two
            ['same', 'Blue Raspberry Nic Salt 10ml', 'Blue Raspberry Nic Salt 10ml - 20mg', 'Elux', [['Flavour', 'Blue Raspberry', 1]], $salt('Blue Raspberry 20mg Nic Salt 10ml', 'IVG', 'blue raspberry'), false],
            ['same', 'Blue Raspberry Nic Salt 10ml', 'Blue Raspberry Nic Salt 10ml - 20mg', 'Elux', [['Flavour', 'Blue Raspberry', 1]], $salt('Blue Raspberry 20mg Nic Salt 10ml', 'Elux Legend', 'blue raspberry'), true],
            // real: one product under two brand fields, which the range tells
            ['same', 'Blueberry Sour Cherry Nic Salt E-Liquid by Seriously Clear Bar Salt 10ml', 'Blueberry Sour Cherry Nic Salt E-Liquid by Seriously Clear Bar Salt 10ml | 20mg', 'Doozy Vape',
                [['Nicotine Strength', '20mg', 1]], $salt('Blueberry Sour Cherry Nic Salt E-Liquid by Seriously Clear Bar Salt 10ml | 20mg', 'Crystal Clear Nic Salts', 'blueberry sour cherry',
                'seriously clear bar'), true],
            // the flavours stand on the cards only: a word of its own on each side
            ['same', 'Elux Nic Salt 10ml', 'Elux Nic Salt 10ml - 20mg', 'Elux', [['Flavour', 'Cherry Ice', 1]], $salt('Elux Nic Salt 10ml - 20mg', 'Elux', 'peach ice'), false],
            ['same', 'Elux Nic Salt 10ml', 'Elux Nic Salt 10ml - 20mg', 'Elux', [['Flavour', 'Cherry Ice', 1]], $salt('Elux Nic Salt 10ml - 20mg', 'Elux', 'cherry ice'), true],
            // real: two coils whose page lists every kind, and one flavour written in two ways
            ['same', 'SMOK Nord Replacement Coils - Regular | Ceramic | Mesh | Mesh-MTL', 'SMOK Nord Replacement Coils - Regular | Ceramic | Mesh | Mesh-MTL - Regular 1.4ohm (5 Pack)', 'Smok',
                [['Resistance', 'Regular 1.4ohm (5 Pack)', 1]], ['SMOK Nord Replacement Coils - Ceramic 1.4 ohm (5 Pack)', 'Smok', null, 'smok nord coils regular ceramic mesh mtl', 'coil', null, 'ceramic', null, null, 5], false],
            ['same', 'Black Jack 10ml Nicotine Salt E-Liquid by Vampire Vape Salts', 'Black Jack 10ml Nicotine Salt E-Liquid by Vampire Vape Salts - 20mg', 'Vampire Vape', [['Strength', '20mg', 1]],
                $salt('Blackjack Nic Salt E-liquid by Vampire Vape 10ml - 20mg', 'Vampire Vape Nic Salts', 'blackjack', 'vampire'), true],
            ['same', 'Titan Pro 15K Prefilled Pod Kit', 'Titan Pro 15K Prefilled Pod Kit - Cherry Fizz', 'Titan', [['Flavour', 'Cherry Fizz', 1]],
                ['Cherry Fizz Titan Pro 15K Prefilled Pod Kit', 'Titan Pro', 20, 'titan pro 15000', 'pod_kit', null, 'cherryfizz', null, 15000, null], true],
            // the page's name says a model its option's name leaves out
            ['same', 'OXVA XLIM Pro 2 Pod Kit', 'OXVA XLIM - Black', 'OXVA', [['Colour', 'Black', 1]], ['Black OXVA XLIM Pod Kit', 'OXVA', null, 'oxva xlim', 'pod_kit', null, 'black', null, null, null], false],
            ['same', 'OXVA XLIM Pod Kit', 'OXVA XLIM - Black', 'OXVA', [['Colour', 'Black', 1]], ['Black OXVA XLIM Pod Kit', 'OXVA', null, 'oxva xlim', 'pod_kit', null, 'black', null, null, null], true],
        ]);
    }

    public function testABottleHoldsLiquidAndPodsDoNot(): void
    {
        $lost = static fn (string $name, string $form, ?int $ml): array => [$name, 'Lost Mary', 20, 'lost mary 6000', $form, null, 'triple mango', $ml, null, null];
        $p = ['Lost Mary BM6000 Refill Bottle 10ml', 'Lost Mary BM6000 Refill Bottle 10ml - Triple Mango 20mg', 'Lost Mary', [['Flavour', 'Triple Mango', 1]]];
        self::assertLooks([
            ['near', ...$p, $lost('Lost Mary BM6000 Prefilled Pods - Triple Mango 20mg', 'prefilled_pod', null), false],
            ['same', ...$p, $lost('Triple Mango Lost Mary BM6000 Refill Bottle 10ml 20mg', 'nic_salt', 10), true],
            // a liquid that leaves its 10ml out is still the 10ml one
            ['same', 'Elux Legend Mr Blue Nic Salt', 'Elux Legend Mr Blue Nic Salt - 20mg', 'Elux', [['Nicotine Strength', '20mg', 1]],
                ['Elux Legend Mr Blue Nic Salt 10ml 20mg', 'Elux', 20, 'elux legend', 'nic_salt', 'salt', 'mr blue', 10, null, null], true],
            // real: "Fizzy Cola Bottles" is a flavour of a liquid, not a bottle
            ['same', 'Kingston Sweets 100ml', 'Fizzy Cola Bottles by Kingston Sweets 100ml E-Liquid Shortfill', 'Kingston Nic Salts',
                [['E-Liquid Flavour', 'Fizzy Cola Bottles', 1], ['Bottle Size', '120ml', 0], ['PG/VG', '30/70', 0]],
                ['Fizzy Cola Bottles Sweets 70/30 Shortfill E-liquid by Kingston 100ml', 'Kingston E-Liquids', 0, 'kingston', 'shortfill', 'shortfill', 'fizzy cola bottles sweets', 100, null, null], true],
        ]);
    }

    public function testBottlesAreAFlavourAndABottleIsLiquidOnlyBesideItsSizeOrRefill(): void
    {
        $ivg = static fn (string $name, string $flavour): array => [$name, 'IVG', null, 'ivg pro 12', 'prefilled_pod', null, $flavour, null, null, null];
        $pro = static fn (string $flavour): array => ['IVG Pro 12 Prefilled Pod', "IVG Pro 12 Prefilled Pod - {$flavour}", 'IVG', [['Flavour', $flavour, 1]]];
        $pick = static fn (string $flavour): array => ["Pick iT Mix iT E liquid - {$flavour} - 100ml", "Pick iT Mix iT E liquid - {$flavour} - 100ml", 'Pick iT Mix iT', [['Bottle Size', '120ml', 0], ['PG/VG', '40/60', 0]]];
        $cola = ['Pick iT Mix iT E liquid - Fizzy Cola Bottles - 100ml', 'Pick iT Mix iT', 0, 'pick it mix', 'shortfill', 'shortfill', 'fizzy cola bottles', 100, null, null];
        self::assertLooks([
            // real item: a new "Fizzy Cola" is not its "Fizzy Cola Bottles"; its own option still is
            ['near', ...$pick('Fizzy Cola'), $cola, false],
            ['same', ...$pick('Fizzy Cola Bottles'), $cola, true],
            ['near', ...$pro('Cola Bottles'), $ivg('IVG Pro 12 Prefilled Pod - Cola', 'cola'), false],
            ['near', ...$pro('Cola'), $ivg('IVG Pro 12 Prefilled Pod - Cola Bottle', 'cola bottle'), false],
            // a "Candy Stick" is not "Candy", and sticks are still sticks
            ['near', ...$pro('Candy Stick'), $ivg('IVG Pro 12 Prefilled Pod - Candy', 'candy'), false],
            ['same', 'Terea Tobacco by IQOS', 'Terea Tobacco Amber - Pack Of 20 Sticks By IQOS', 'IQOS', [['Pack Size', '20 Sticks', 0]],
                ['Terea Tobacco Amber - Pack Of 20 Sticks By IQOS', 'IQOS', null, 'iqos terea tobacco sticks', 'other', null, 'amber', null, null, null], true],
            // the flavour in the name of a pod whose card has no kind does not make it a bottle of liquid
            ['same', 'IVG Pro 12', 'IVG Pro 12 - Cola Bottle', 'IVG', [['Flavour', 'Cola Bottle', 1]], $ivg('IVG Pro 12 Prefilled Pod - Cola Bottle', 'cola bottle'), true],
            // a bottle beside its size, or "refill", is one: the word says nothing, and it is not the item of pods
            ['same', ...$pick('Fizzy Cola Bottles 100ml Bottle'), $cola, true],
            ['same', 'Triple Mango Nic Salt', 'Triple Mango Nic Salt 10ml Bottle - 20mg', 'Lost Mary', [['Nicotine Strength', '20mg', 1]],
                ['Triple Mango Nic Salt 10ml by Lost Mary 20mg', 'Lost Mary', 20, 'lost mary', 'nic_salt', 'salt', 'triple mango', 10, null, null], true],
            ['same', 'Lost Mary BM6000', 'Lost Mary BM6000 10ml Bottle - Triple Mango 20mg', 'Lost Mary', [['Flavour', 'Triple Mango', 1]],
                ['Triple Mango Lost Mary BM6000 10ml Bottle 20mg', 'Lost Mary', 20, 'lost mary 6000', 'prefilled_pod', null, 'triple mango', null, null, null], false],
        ]);
    }

    public function testAWordTypedTogetherWithTheRangesIsStillThatWord(): void
    {
        $angel = static fn (string $flavour): array => ['Angel 1200 Prefilled Pod Kit', "Angel 1200 Prefilled Pod Kit - {$flavour}", 'Vapes Bars', [['Flavour', $flavour, 1]]];
        $item = static fn (string $name, string $flavour): array => [$name, 'Vapes Bars', null, 'angel 1200', 'pod_kit', null, $flavour, null, 1200, null];
        $fakher = ['Berry Blue Al Fakher 30K Hypermax Prefilled Pod Kit', 'Berry Blue Al Fakher 30K Hypermax Prefilled Pod Kit', 'Al Fakher', [['Flavour', 'Berry Blue', 1]]];
        self::assertLooks([
            // real (CW-007890, CW-007892): a space missing in the item's name
            ['same', ...$angel('Pink Edition'), $item('Pink EditionAngel 1200 Kit', 'pink'), true],
            ['other', ...$angel('Pink Edition'), $item('Yellow EditionAngel 1200 Kit', 'yellow'), false],
            // two words of a flavour the other way round are not the one word: "Berry Blue" is not "Blueberry"
            ['near', ...$fakher, ['Blueberry Al Fakher 30K Hypermax Prefilled Pod Kit', 'Al Fakher', null, 'al fakher hypermax 30000', 'pod_kit', null, 'blueberry', null, 30000, null], false],
        ]);
    }

    public function testACardThatContradictsItsItemsOwnNameDoesNotStopAnOptionOfThatVeryName(): void
    {
        $ivg = static fn (string $name, ?int $mg = 3, ?string $flavour = 'strawberry sensation original'): array => [$name, 'IVG Nic Salts', $mg, 'ivg', 'e_liquid', 'salt', $flavour, 10, null, null];
        $berry = ['Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml', 'Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml | 3mg', 'IVG', [['Nicotine Strength', '3mg', 1]]];
        $elux = static fn (string $name, int $mg, string $flavour): array => [$name, 'Elux', $mg, 'elux legend', 'nic_salt', null, $flavour, 10, null, null];
        self::assertLooks([
            // real (CW-011176): the name says e-liquid, the card nic salt; the same with a card's wrong strength, and its wrong flavour
            ['same', ...$berry, $ivg('Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml - 3mg'), true],
            ['same', ...$berry, $ivg('Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml - 3mg', 6), true],
            ['same', ...$berry, $ivg('Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml - 3mg', 3, 'tobacco'), true],
            // the same words in another order: the cards are asked, as before
            ['same', ...$berry, $ivg('IVG Strawberry Sensation Original 50/50 E-Liquid 10ml 3mg'), false],
            // what the very name does not say, the cards may still tell apart: the strength and the flavour the option chose, the kind its page says, the brand
            ['same', 'Elux Legend 10ml', 'Elux Legend 10ml | Mr Blue', 'Elux', [['Nicotine Strength', '10mg', 1]], $elux('Elux Legend 10ml - Mr Blue', 20, 'mr blue'), false],
            ['same', 'Elux Legend Nic Salt', 'Elux Legend 10ml | 10mg', 'Elux', [['Flavour', 'Cherry Ice', 1]], $elux('Elux Legend 10ml - 10mg', 10, 'peach ice'), false],
            ['same', 'Lost Mary BM6000 Prefilled Pods', 'Lost Mary BM6000 | Triple Mango', 'Lost Mary', [['Flavour', 'Triple Mango', 1]],
                ['Lost Mary BM6000 - Triple Mango', 'Lost Mary', null, 'lost mary 6000', 'pod_kit', null, 'triple mango', null, 6000, null], false],
            ['same', 'Blue Raspberry Nic Salt 10ml', 'Blue Raspberry Nic Salt 10ml - 20mg', 'Elux', [], ['Blue Raspberry Nic Salt 10ml | 20mg', 'IVG', 20, 'ivg', 'nic_salt', 'salt', 'blue raspberry', 10, null, null], false],
        ]);
    }

    public function testTwoVeryLongNamesAreComparedInLittleMemory(): void
    {
        // 511 letters in common and another one at the end, as long as a name can be: never letter by letter (57 MB for this pair before)
        $name = str_repeat("\u{7535}", 511);
        [$p, $s] = [self::option($name . "\u{5B50}", $name . "\u{5B50}", 'Elux'), self::item([$name . "\u{70DF}", 'Elux', null, null, null, null, null, null, null, null])];
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $look = self::compare($p, $s)['look'];
        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before, 'the memory it needs');
        self::assertSame(SameItem::OTHER, $look);
        self::assertSame(SameItem::SAME, self::compare($p, self::item([$name . "\u{5B50}", 'Elux', null, null, null, null, null, null, null, null]))['look'], 'the very same long word');
    }

    // ---- The second outside review (30 Dec 2026): one test per rule, in both directions. "Real" as above. ----

    public function testTheOptionsOwnFlavourIsNotTheCardsThoughTheCardsRangeHoldsItsWords(): void
    {
        $elux = static fn (?string $flavour, string $line, string $name = 'Elux 20mg Nic Salt 10ml'): array => [$name, 'Elux', 20, $line, 'nic_salt', 'salt', $flavour, 10, null, null];
        $cherry = ['Elux Nic Salt 10ml', 'Elux Nic Salt 10ml - 20mg', 'Elux', [['Flavour', 'Cherry Ice', 1]]];
        self::assertLooks([
            // the range names the page's products ("cherry peach"): "cherry" there is not this item's flavour
            ['same', ...$cherry, $elux('peach ice', 'elux cherry peach'), false],
            ['same', ...$cherry, $elux('cherry ice', 'elux cherry peach'), true],
            // only one of the two is known: nothing to hold against it
            ['same', ...$cherry, $elux(null, 'elux cherry peach'), true],
            ['same', 'Elux Nic Salt 10ml', 'Elux Nic Salt 10ml - 20mg', 'Elux', [], $elux('peach ice', 'elux cherry peach'), true],
            // one flavour with a word more or in one word is still no contradiction
            ['same', ...$cherry, $elux('cherry', 'elux'), true],
            ['same', ...$cherry, $elux('cherryice', 'elux'), true],
        ]);
    }

    public function testABrandOfCommonWordsIsStillAnotherBrand(): void
    {
        $razz = static fn (string $brand, ?string $line = null, string $name = 'Blue Raspberry 20mg Nic Salt 10ml'): array => [$name, $brand, 20, $line, 'nic_salt', 'salt', 'blue raspberry', 10, null, null];
        $p = static fn (string $brand): array => ['Blue Raspberry Nic Salt 10ml', 'Blue Raspberry Nic Salt 10ml - 20mg', $brand, [['Flavour', 'Blue Raspberry', 1]]];
        self::assertLooks([
            // neither name says a brand, the cards say two: one of them has common words only
            ['same', ...$p('Elux'), $razz('Bar Juice 5000'), false],
            ['same', ...$p('Bar Juice 5000'), $razz('Elux'), false],
            ['same', ...$p('Bar Juice 5000'), $razz('Bar Juice 5000'), true],
            ['same', ...$p('Elux'), $razz(''), true],
            // both of common words only
            ['same', ...$p('Bar Series'), $razz('Bar Juice 5000'), false],
            ['same', ...$p('Bar Juice'), $razz('Bar Juice 5000'), true],
            // the range or the name of one side says the other's brand
            ['same', ...$p('Elux'), $razz('Bar Juice 5000', 'elux'), true],
            ['same', ...$p('Bar Juice 5000'), $razz('Elux', 'bar juice 5000'), true],
            // real: a shop's or a wholesaler's name as the brand, the product's own in the name
            ['same', 'Hawcos x Lost Mary Pro Max 7000', 'Hawcos x Lost Mary Pro Max 7000 - Blueberry Sour Raspberry', 'Vapes Bars', [['Flavour', 'Blueberry Sour Raspberry', 1]],
                ['Blueberry Sour Raspberry Hawcos x Lost Mary Pro Max 7000 Prefilled Kit', 'Lost Mary', null, 'hawcos lost mary pro max 7000', 'pod_kit', null, 'blueberry sour raspberry', 10, 7000, null], true],
            ['same', 'Banana Ice Nic Salt E-Liquid by Diamond Salts 10ml', 'Banana Ice Nic Salt E-Liquid by Diamond Salts 10ml | 10mg', 'Diamond Salts', [['Nicotine Strength', '10mg', 1]],
                ['Banana Ice Nic Salt E-Liquid by Diamond Salts 10ml | 10mg', 'Vapes Bar Salts', 10, 'diamond', 'nic_salt', 'salt', 'banana ice', 10, null, null], true],
        ]);
    }

    public function testNumbersBeforeOneUnitTheyShareAreAListOfIt(): void
    {
        $bvc = ['Aspire bvc coils| 5 packs in 1.6/1.8/2.1Ω', 'Aspire bvc coils| 5 packs in 1.6/1.8/2.1Ω - 1.6 Ohm', 'Aspire', [['Ohms', '1.6 Ohm', 1]]];
        $aspire = static fn (string $ohm): array => ["Aspire Multi-Compatible BVC Coils 5 Pack - {$ohm} ohm", 'Aspire', null, null, 'coil', null, null, null, null, 5];
        $crown = ['Uwell Crown M Replacement Coils | 0.8 / 0.4 Ohm', 'Uwell', null, null, 'coil', null, null, null, null, null];
        $novo = static fn (string $name): array => [$name, 'Smok', null, 'smok novo', 'refill_pod_cartridge', null, null, null, null, null];
        self::assertLooks([
            // real: the page lists three, the option chose the first (it was "2.1ohm here, 1.6ohm there", another product)
            ['near', ...$bvc, $aspire('1.6'), false],
            ['other', ...$bvc, $aspire('1.8'), false],
            // real: a coil of two ohms, and the page's coil of another
            ['same', 'Uwell Crown M Replacement Coils', 'Uwell Crown M Replacement Coils | 0.8 / 0.4 Ohm', 'Uwell', [['Resistance', '0.8 / 0.4 Ohm', 1]], $crown, true],
            ['other', 'Uwell Crown M Replacement Coils', 'Uwell Crown M Replacement Coils | 0.6 ohm', 'Uwell', [['Resistance', '0.6 ohm', 1]], $crown, false],
            // the choice is one of the list, the item says the other one after it
            ['other', 'SMOK Novo Pods 1.2/0.8ohm Meshed', 'SMOK Novo Pods 1.2/0.8ohm Meshed', 'Smok', [['Resistance', '1.2', 1]], $novo('SMOK Novo Pods 1.2/0.8ohm 0.8ohm Meshed'), false],
            ['same', 'SMOK Novo Pods 1.2/0.8ohm Meshed', 'SMOK Novo Pods 1.2/0.8ohm Meshed', 'Smok', [['Resistance', '0.8', 1]], $novo('SMOK Novo Pods 1.2/0.8ohm 0.8ohm Meshed'), true],
            // a range's number beside a size or a strength is no list of them
            ['same', 'Elf Bar 600 / 20mg Mango', 'Elf Bar 600 / 20mg Mango', 'Elf Bar', [], ['Elf Bar 600 20mg Mango', 'Elf Bar', 20, 'elf bar 600', 'disposable', null, 'mango', null, null, null], true],
            ['same', 'Lost Mary BM6000 / 10ml Mango', 'Lost Mary BM6000 / 10ml Mango', 'Lost Mary', [], ['Lost Mary BM6000 10ml Mango', 'Lost Mary', null, 'lost mary 6000', 'nic_salt', null, 'mango', 10, null, null], true],
        ]);
        // nor is a model's number, a pack or a mix: only numbers with a decimal point are read as a list (all of the stores' and CW's own are)
        $novo2 = static fn (string $n): array => ["Smok Novo {$n} / 2ml Replacement Pod - 2ml Transparent", 'Smok', null, 'smok novo', 'refill_pod_cartridge', null, null, 2, null, null];
        $xros = static fn (string $n): array => ["Vaporesso XROS {$n} / 0.6ohm Pod - 0.6ohm", 'Vaporesso', null, 'vaporesso xros', 'refill_pod_cartridge', null, null, null, null, null];
        $mix = static fn (string $m): array => ["Riot Mango Shortfill {$m} / 100ml - 100ml", 'Riot', 0, 'riot', 'shortfill', null, 'mango', 100, null, null];
        $gum = 'Bubblegum Ice Nicotine Pouches by Kingston | Pack of 20';
        self::assertLooks([
            ['other', 'Smok Novo 4 / 2ml Replacement Pod', 'Smok Novo 4 / 2ml Replacement Pod - 2ml Transparent', 'Smok', [['Colour', 'Transparent', 1]], $novo2('5'), false],
            ['same', 'Smok Novo 4 / 2ml Replacement Pod', 'Smok Novo 4 / 2ml Replacement Pod - 2ml Transparent', 'Smok', [['Colour', 'Transparent', 1]], $novo2('4'), true],
            ['other', 'Vaporesso XROS 4 / 0.6ohm Pod', 'Vaporesso XROS 4 / 0.6ohm Pod - 0.6ohm', 'Vaporesso', [['Resistance', '0.6ohm', 1]], $xros('5'), false],
            ['same', 'Vaporesso XROS 4 / 0.6ohm Pod', 'Vaporesso XROS 4 / 0.6ohm Pod - 0.6ohm', 'Vaporesso', [['Resistance', '0.6ohm', 1]], $xros('4'), true],
            ['other', 'Riot Mango Shortfill 50/50 / 100ml', 'Riot Mango Shortfill 50/50 / 100ml - 100ml', 'Riot', [['Size', '100ml', 1]], $mix('70/30'), false],
            ['same', 'Riot Mango Shortfill 50/50 / 100ml', 'Riot Mango Shortfill 50/50 / 100ml - 100ml', 'Riot', [['Size', '100ml', 1]], $mix('50/50'), true],
            ['same', $gum, "{$gum} / 28mg", 'Kingston', [['Nicotine Strength', '28mg', 1]], ["{$gum} | 28mg", 'Kingston', 28, 'kingston', 'nicotine_pouch', null, 'bubblegum ice', null, null, 20], true],
        ]);
    }

    public function testAStrokeBetweenTwoValuesOfOneKindIsAListAndBetweenTwoKindsIsNot(): void
    {
        $peach = static fn (string $name): array => [$name, 'Elux', null, 'elux legend', 'nic_salt', 'salt', 'peach', 10, null, null];
        $novo = ['SMOK Novo Pods 0.8ohm | 1.2ohm - Meshed', 'SMOK Novo Pods 0.8ohm | 1.2ohm - Meshed', 'Smok', [['Resistance', '1.2ohm', 1]]];
        self::assertLooks([
            // its own value first, the page's list after it: nobody knows which is its own (as with "/")
            ['near', 'Elux Legend Peach Nic Salt 10ml', 'Elux Legend Peach Nic Salt 10ml - 10mg', 'Elux', [['Nicotine Strength', '10mg', 1]], $peach('10mg Elux Legend Peach Nic Salt 10ml (10mg | 20mg)'), false],
            ['near', ...$novo, ['0.8ohm SMOK Novo Meshed Pods (0.8ohm | 1.2ohm)', 'Smok', null, 'smok novo', 'refill_pod_cartridge', null, null, null, null, null], false],
            // "10ml | 20mg" is a size and a strength of its own
            ['same', 'Elux Legend Peach Nic Salt 10ml', 'Elux Legend Peach Nic Salt 10ml | 10mg', 'Elux', [['Nicotine Strength', '10mg', 1]], $peach('Elux Legend Peach Nic Salt 10ml | 10mg'), true],
            ['other', 'Elux Legend Peach Nic Salt 10ml', 'Elux Legend Peach Nic Salt 10ml | 10mg', 'Elux', [['Nicotine Strength', '10mg', 1]], $peach('Elux Legend Peach Nic Salt 10ml | 20mg'), false],
        ]);
    }

    public function testTheModelAnOptionChoseOfItsPagesListIsItsOwn(): void
    {
        // Real: CW-000172 to CW-000177, six coils of one page whose name lists them. The option's name says its own last, or the choice alone does.
        $list = 'HorizonTech Falcon Coils - F1/F2/F3/M1/M2/M-Triple';
        $coils = ['F1 0.2ohm', 'F2 0.2ohm', 'M-Triple 0.15ohm', 'M1 0.15ohm', 'M2 0.16ohm', 'M1+ 0.16ohm'];
        $rows = [];
        foreach ($coils as $mine) {
            foreach ($coils as $its) {
                foreach (["{$list} - {$mine}", $list] as $name) {
                    $rows[] = [$mine === $its ? 'same' : 'other', $list, $name, 'HorizonTech', [['Resistance', $mine, 1]],
                        ["{$list} - {$its}", 'HorizonTech', null, 'horizontech falcon coils 1 2 3', 'coil', null, 'm triple', null, null, null], $mine === $its];
                }
            }
        }
        self::assertLooks($rows);
        self::assertLooks([
            // two colours of one name are no list of models: the choice is said once on both sides
            ['same', 'Vaporesso Luxe Q Pod Kit', 'Vaporesso Luxe Q Pod Kit - Blue/Black', 'Vaporesso', [['Colour', 'Blue/Black', 1]],
                ['Vaporesso Luxe Q Pod Kit - Blue/Black', 'Vaporesso', null, 'vaporesso luxe q', 'pod_kit', null, 'blue black', null, null, null], true],
            // real: "/" and "|" in one name make no list
            ['same', 'Bloody Bar Ultra Twist 20K Prefilled Vape Kit', 'Fresh Mint / Spearmint | Bloody Bar Ultra Twist 20K Prefilled Vape Kit', 'Bloody Bar', [['Flavour', 'Fresh Mint / Spearmint', 1]],
                ['Fresh Mint / Spearmint | Bloody Bar Ultra Twist 20K Prefilled Vape Kit', 'Bloody Bar', null, 'bloody bar ultra twist 20000', 'pod_kit', null, 'fresh mint spearmint', null, 20000, null], true],
            // three parts of one name behind the same sign are no list either: the item says none of the others
            ['same', 'Suicide Mods X Dovpo Abyss Button', 'Suicide Mods X Dovpo Abyss Button / Round / Matte Black', 'Suicide Mods', [['Shape', 'Round', 1], ['Colour', 'Matte Black', 1]],
                ['Suicide Mods X Dovpo Abyss Button - Round - Matte Black', 'Suicide Mods', null, null, 'accessory', null, null, null, null, null], true],
            ['same', 'Killa Dry', 'Killa / Dry / Mint / 16mg', 'Killa', [['Flavour', 'Mint', 1]], ['Killa Dry 16mg - Mint', 'Killa', 16, 'killa dry', 'nicotine_pouch', null, 'mint', null, null, null], true],
        ]);
    }

    public function testCapitalsGluedBehindAWordAreAModelComparedAsTheyAre(): void
    {
        $kit = static fn (string $name, string $brand): array => ["{$name} Kit - Black", $brand, null, null, 'pod_kit', null, 'black', null, null, null];
        $p = static fn (string $name, string $brand): array => ["{$name} Kit", "{$name} Kit - Black", $brand, [['Colour', 'Black', 1]]];
        self::assertLooks([
            // no plural, no letter typed wrong
            ['other', ...$p('Vaporesso ArmourGS', 'Vaporesso'), $kit('Vaporesso ArmourG', 'Vaporesso'), false],
            ['other', ...$p('Vaporesso ArmourG', 'Vaporesso'), $kit('Vaporesso ArmourGS', 'Vaporesso'), false],
            ['other', ...$p('Uwell CaliburnG', 'Uwell'), $kit('Uwell CaliburnX', 'Uwell'), false],
            ['same', ...$p('Uwell CaliburnG', 'Uwell'), $kit('Uwell CaliburnG', 'Uwell'), true],
            // the same model with a space, or in other letters
            ['same', ...$p('Uwell CaliburnG', 'Uwell'), $kit('Uwell Caliburn G', 'Uwell'), true],
            ['same', ...$p('Aspire PockeX', 'Aspire'), $kit('Aspire Pocke X', 'Aspire'), true],
            ['same', ...$p('Aspire PockeX', 'Aspire'), $kit('Aspire Pockex', 'Aspire'), true],
            // a word in capitals is a word: its plural is still it
            ['same', ...$p('SMOK NORDS', 'Smok'), $kit('Smok Nord', 'Smok'), true],
            // real
            ['same', 'Aspire PockeX Replacement Coils', 'Aspire PockeX Replacement Coils - 0.6 ohm', 'Aspire', [['Resistance', '0.6 ohm', 1]],
                ['Aspire PockeX Replacement Coils - 0.6 ohm', 'Aspire', null, null, 'coil', null, null, null, null, null], true],
        ]);
    }

    public function testASizeBehindAStrokeDoesNotTakeThePagesModelWithIt(): void
    {
        $xlim = static fn (string $page): array => [$page, 'OXVA XLIM - Black', 'OXVA', [['Colour', 'Black', 1]]];
        $item = static fn (string $name, string $line): array => [$name, 'OXVA', null, $line, 'pod_kit', null, 'black', null, null, null];
        self::assertLooks([
            ['same', ...$xlim('OXVA XLIM Pro 2 Pod Kit | 2ml'), $item('Black OXVA XLIM Pod Kit', 'oxva xlim'), false],
            ['same', ...$xlim('OXVA XLIM Pro 2 | Pod Kit'), $item('Black OXVA XLIM Pod Kit', 'oxva xlim'), false],
            ['same', ...$xlim('OXVA XLIM Pod Kit | 2ml'), $item('Black OXVA XLIM Pod Kit', 'oxva xlim'), true],
            // a list of models is still the page's, not the option's
            ['same', ...$xlim('OXVA XLIM Pod Kit | Pro | Pro 2'), $item('Black OXVA XLIM Pod Kit', 'oxva xlim'), true],
            ['same', 'SMOK TFV12 Prince Coils - Q4 | M4 | X6 | T10', 'SMOK TFV12 Prince - Mesh', 'Smok', [['Type', 'Mesh', 1]], ['SMOK TFV12 Prince Mesh Coils', 'Smok', null, 'smok prince coils 12', 'coil', null, 'mesh', null, null, null], true],
        ]);
    }

    public function testAPrefilledDisposableIsADisposable(): void
    {
        $bm = static fn (string $name): array => [$name, 'Lost Mary', 20, 'lost mary 600', null, null, 'cherry ice', null, null, null];
        $page = ['Lost Mary BM600 Prefilled Pod Kit', 'Lost Mary BM600 Prefilled Pod Kit - Cherry Ice 20mg', 'Lost Mary', [['Flavour', 'Cherry Ice', 1]]];
        self::assertLooks([
            ['near', ...$page, $bm('Cherry Ice Lost Mary BM600 Prefilled Disposable Vape 20mg'), false],
            ['same', 'Lost Mary BM600 Disposable Vape', 'Lost Mary BM600 Disposable Vape - Cherry Ice 20mg', 'Lost Mary', [['Flavour', 'Cherry Ice', 1]], $bm('Cherry Ice Lost Mary BM600 Prefilled Disposable Vape 20mg'), true],
            // "prefilled" alone is still a pod's word
            ['near', 'Lost Mary BM600 Prefilled', 'Lost Mary BM600 Prefilled - Cherry Ice 20mg', 'Lost Mary', [['Flavour', 'Cherry Ice', 1]], $bm('Cherry Ice Lost Mary BM600 Disposable Vape 20mg'), false],
            // real (CW-001878): a name that says disposable and pods says neither
            ['same', 'Elf Bar Mate P1 Prefilled E-Liquid Pods (Pack of 2)', 'Blue Razz Lemonade Elf Bar Mate P1 Prefilled E-Liquid Pods (Pack of 2)', 'Elf Bar', [['Flavour', 'Blue Razz Lemonade', 1]],
                ['Blue Razz Lemonade Disposable Vapes Elf Bar Mate P1 Prefilled E-Liquid Pods (Pack of 2)', 'Elf Bar', 20, 'elf bar mate 1', 'prefilled_pod', null, 'blue razz lemonade', null, null, 2], true],
        ]);
    }

    public function testACoilIsNotAPodWhereItsCardHasNoKind(): void
    {
        $item = static fn (string $name, ?string $form = null): array => [$name, 'Smok', null, 'smok nord', $form, null, 'mesh', null, null, null];
        $pods = ['SMOK Nord Mesh Pods', 'SMOK Nord Mesh Pods 0.6ohm', 'Smok', [['Resistance', '0.6ohm', 1]]];
        $coils = ['SMOK Nord Mesh Coils', 'SMOK Nord Mesh Coils 0.6ohm', 'Smok', [['Resistance', '0.6ohm', 1]]];
        self::assertLooks([
            ['same', ...$pods, $item('SMOK Nord Mesh Coils 0.6ohm'), false],
            ['same', ...$pods, $item('SMOK Nord Mesh Pods 0.6ohm'), true],
            ['same', ...$coils, $item('SMOK Nord Mesh Pods 0.6ohm'), false],
            ['same', ...$coils, $item('SMOK Nord Mesh Coils 0.6ohm'), true],
            // pods sold with a coil, or without one, are pods (real: CW-015415 "Smok Nord Pod 5ml (No Coil)")
            ['same', ...$pods, $item('SMOK Nord Mesh Pods With Coils 0.6ohm'), true],
            ['same', ...$coils, $item('SMOK Nord Mesh Pods With Coils 0.6ohm'), false],
            ['same', 'Smok Nord Pod 5ml (No Coil)', 'Smok Nord Pod 5ml (No Coil)', 'Smok', [], ['Smok Nord Pod 5ml (No Coil)', 'Smok', null, null, null, null, null, null, null, null], true],
            // a coil for pods is a coil
            ['same', ...$coils, $item('SMOK Nord Mesh Coils for Pods 0.6ohm'), true],
            // a name that says both says neither
            ['same', ...$pods, $item('SMOK Nord Mesh Coils & Pods 0.6ohm'), true],
        ]);
    }

    public function testAnAttributesNameSaysWhatItsNumberIs(): void
    {
        $e = static fn (string $mix): array => ["Strawberry E-liquid 10ml by Vampire Vape {$mix} 6mg", 'Vampire Vape', 6, 'vampire', 'e_liquid', 'freebase', 'strawberry', 10, null, null];
        $p = static fn (string $name, string $value, string $mix = '', int $own = 0): array => ['Strawberry E-liquid 10ml by Vampire Vape', trim("Strawberry E-liquid 10ml by Vampire Vape {$mix}") . ' 6mg', 'Vampire Vape',
            [['Flavour', 'Strawberry', 1], [$name, $value, $own]]];
        $killa = static fn (string $name, string $value): array => ['Killa Nicotine Pouches', 'Killa Banana Ice Nicotine Pouches', 'Killa', [['Flavour', 'Banana Ice', 1], [$name, $value, 1]]];
        $pouch = static fn (string $mg): array => ["Killa Banana Ice Nicotine Pouches {$mg}", 'Killa', null, 'killa', 'other', null, 'banana ice', null, null, null];
        self::assertLooks([
            // "PG/VG" = "70/30" is 30VG: a person looks (the shops write one item's mix in both orders, so the field alone is no proof)
            ['near', ...$p('PG/VG', '70/30'), $e('70VG/30PG'), false],
            ['near', ...$p('PG/VG', '70/30', '', 1), $e('70VG/30PG'), false],
            ['same', ...$p('PG/VG', '30/70'), $e('70VG/30PG'), true],
            ['same', ...$p('VG/PG', '70/30'), $e('70VG/30PG'), true],
            ['same', ...$p('PG/VG', '70/30'), $e('70/30'), true],
            // the name says the mix by its letters: it goes before the field
            ['same', ...$p('PG/VG', '70/30', '70VG/30PG'), $e('70VG/30PG'), true],
            ['other', ...$p('PG/VG', '70/30', '70VG/30PG'), $e('30VG/70PG'), false],
            // a strength per gram
            ['near', ...$killa('Strength (mg/g)', '16'), $pouch('16mg/pouch'), false],
            ['same', ...$killa('Strength (mg/g)', '16'), $pouch('16mg/g'), true],
            ['other', ...$killa('Strength (mg/g)', '16'), $pouch('8mg/g'), false],
        ]);
        // two options of one page whose field has the two orders are not told apart by it; two whose names say the letters are
        $side = static function (array $row): array {
            $o = self::option(...$row);
            return SameItem::option($o, ItemSuggestions::card($o));
        };
        self::assertFalse(SameItem::apart($side($p('PG/VG', '70/30')), $side($p('PG/VG', '30/70'))));
        self::assertTrue(SameItem::apart($side($p('PG/VG', '30/70', '70VG/30PG')), $side($p('PG/VG', '30/70', '30VG/70PG'))));
    }

    public function testARefillBottleIsNotSaidToBePods(): void
    {
        $lost = static fn (string $name, ?string $form): array => [$name, 'Lost Mary', 20, 'lost mary 6000', $form, null, 'cherry ice', null, null, null];
        $bottle = ['Lost Mary BM6000 Refill Bottle 10ml', 'Lost Mary BM6000 Refill Bottle 10ml - Cherry Ice 20mg', 'Lost Mary', [['Flavour', 'Cherry Ice', 1]]];
        $said = static function (array $p, array $s): array {
            $p = self::option(...$p);
            $card = ItemSuggestions::card($p);
            [$option, $item] = [SameItem::option($p, $card), SameItem::item(self::item($s))];
            return [SameItem::diff(SameItem::compare($option, $item)), ItemSuggestions::differs($card, self::item($s), $option, $item)];
        };
        // the names say a liquid and a disposable, never "this one is pods"
        self::assertSame([['values' => [['10ml', null]]], [['kind', 'liquid', 'disposable']]], $said($bottle, $lost('Lost Mary BM6000 Disposable Vape - Cherry Ice 20mg', 'disposable')));
        // refill pods are pods, as before
        self::assertSame(['values' => [['pods', 'disposable']]],
            $said(['Lost Mary BM6000 Refill Pods', 'Lost Mary BM6000 Refill Pods - Cherry Ice 20mg', 'Lost Mary', [['Flavour', 'Cherry Ice', 1]]], $lost('Lost Mary BM6000 Disposable Vape - Cherry Ice 20mg', 'disposable'))[0]);
        self::assertSame([[], []], $said($bottle, $lost('Lost Mary BM6000 Refill Bottle 10ml - Cherry Ice 20mg', 'nic_salt')), 'the same bottle');
    }

    /** The third outside review (30 Dec 2026): each of these was a filled "Yes" for another product, or a sentence that was not true. */
    public function testWhatTheThirdReviewFound(): void
    {
        $falcon = static fn (string $list, string $mine, string $variant = ''): array => ["HorizonTech Falcon Coils {$list}", $variant === '' ? "HorizonTech Falcon Coils {$list}" : $variant, 'HorizonTech', [['Type', $mine, 1]]];
        $coil = static fn (string $list, string $its): array => ["HorizonTech Falcon Coils {$list} - {$its}", 'HorizonTech', null, 'horizontech falcon', 'coil', null, null, null, null, null];
        $smok = static fn (string $list, string $mine): array => ["SMOK Novo Pods {$list}", "SMOK Novo Pods {$list}", 'Smok', [['Resistance', $mine, 1]]];
        $novo = static fn (string $name): array => ["SMOK Novo Pods {$name}", 'Smok', null, 'smok novo', 'refill_pod_cartridge', null, null, null, null, null];
        $killa = static fn (string $name, string $value): array => ['Killa Nicotine Pouches', 'Killa Banana Ice Nicotine Pouches', 'Killa', [['Flavour', 'Banana Ice', 1], [$name, $value, 1]]];
        $pouch = static fn (string $mg): array => ["Killa Banana Ice Nicotine Pouches {$mg}", 'Killa', null, 'killa', 'other', null, 'banana ice', null, null, null];
        $berry = static fn (string $mix): array => ['Strawberry E-liquid 10ml by Vampire Vape', 'Strawberry E-liquid 10ml by Vampire Vape 6mg', 'Vampire Vape', [['Flavour', 'Strawberry', 1], ['PG/VG', $mix, 0]]];
        $vampire = static fn (string $mix): array => ["Strawberry E-liquid 10ml by Vampire Vape {$mix} 6mg", 'Vampire Vape', 6, 'vampire', 'e_liquid', 'freebase', 'strawberry', 10, null, null];
        $xlim = static fn (string $name, string $line): array => [$name, 'OXVA', null, $line, 'pod_kit', null, 'black', 2, null, null];
        $caps = static fn (string $model): array => ["UWELL {$model} POD KIT", "UWELL {$model} POD KIT BLACK", 'Uwell', [['Colour', 'BLACK', 1]]];
        $kit = static fn (string $name): array => [$name, 'Uwell', null, 'uwell', 'pod_kit', null, 'black', null, null, null];
        self::assertLooks([
            // a page's list of two models, and a list only the page has
            ['other', ...$falcon('F1/F2', 'F1 0.2ohm'), $coil('F1/F2', 'F2 0.2ohm'), false],
            ['same', ...$falcon('F1/F2', 'F1 0.2ohm'), $coil('F1/F2', 'F1 0.2ohm'), true],
            ['other', ...$falcon('F1/F2/F3', 'F1 0.2ohm', '0.2ohm'), $coil('F1/F2/F3', 'F2 0.2ohm'), false],
            // one unit for two numbers with "|" between them
            ['other', ...$smok('1.2 | 0.8ohm', '1.2'), $novo('1.2 | 0.8ohm - 0.8ohm'), false],
            ['same', ...$smok('1.2 | 0.8ohm', '0.8'), $novo('1.2 | 0.8ohm - 0.8ohm'), true],
            ['other', ...$smok('1.2 | 1ohm', '1.2ohm'), $novo('1.2 | 1ohm - 1ohm'), false],
            ['same', ...$smok('1.2 | 1ohm', '1.2ohm'), $novo('1.2 | 1ohm - 1.2ohm'), true],
            // a decimal comma
            ['other', ...$smok('1,2/0,8ohm', '1,2'), $novo('1,2/0,8ohm - 0,8ohm'), false],
            ['same', ...$smok('1,2/0,8ohm', '0,8'), $novo('1.2/0.8ohm - 0.8ohm'), true],
            ['other', ...$killa('Strength (mg/pouch)', '9,6'), $pouch('6mg/pouch'), false],
            ['same', ...$killa('Strength (mg/pouch)', '9,6'), $pouch('9.6mg/pouch'), true],
            ['other', ...$smok('0,15ohm', '0,15ohm'), $novo('0,2ohm'), false],
            ['same', ...$smok('0,15ohm', '0,15ohm'), $novo('0.15ohm'), true],
            // "10,20mg" is a list, "10,000" is a thousand, "G2,2ml" a model and a size, "Version 1.0" no size
            ['same', 'Uwell Caliburn G2 Pods', 'Uwell Caliburn G2,2ml Pods', 'Uwell', [], ['Uwell Caliburn G2 Pods 2ml', 'Uwell', null, 'uwell caliburn 2', 'prefilled_pod', null, null, 2, null, null], true],
            ['other', 'Vaporesso XROS Pods Version 1.0 | 2ml', 'Vaporesso XROS Pods Version 1.0 | 2ml', 'Vaporesso', [['Size', '2ml', 1]],
                ['Vaporesso XROS Pods Version 2.0 | 2ml', 'Vaporesso', null, 'vaporesso xros', 'prefilled_pod', null, null, 2, null, null], false],
            ['other', ...$killa('Strength', '10.2mg'), $pouch('10,20mg'), false],
            ['same', 'Hayati Pro Max 10,000 Mango', 'Hayati Pro Max 10,000 Mango 20mg', 'Hayati', [], ['Hayati Pro Max 10,000 Mango 20mg', 'Hayati', 20, 'hayati pro max', 'prefilled_pod', null, 'mango', null, 10000, null], true],
            // the field's name says per gram though its value says mg
            ['near', ...$killa('Strength (mg/g)', '16mg'), $pouch('16mg/pouch'), false],
            ['same', ...$killa('Strength (mg/g)', '16mg'), $pouch('16mg/g'), true],
            // a mix written with another sign
            ['near', ...$berry('70-30'), $vampire('70VG/30PG'), false],
            ['same', ...$berry('30-70'), $vampire('70VG/30PG'), true],
            // the 2 of "2ml" is not the page's "Pro 2"
            ['same', 'OXVA XLIM Pro 2 Pod Kit | 2ml', 'OXVA XLIM Pro Pod Kit 2ml - Black', 'OXVA', [['Colour', 'Black', 1]], $xlim('Black OXVA XLIM Pro Pod Kit 2ml', 'oxva xlim pro'), false],
            ['same', 'OXVA XLIM Pro Pod Kit | 2ml', 'OXVA XLIM Pro Pod Kit 2ml - Black', 'OXVA', [['Colour', 'Black', 1]], $xlim('Black OXVA XLIM Pro Pod Kit 2ml', 'oxva xlim pro'), true],
            // a pod kit sold with a bottle is a pod kit
            ['near', 'Lost Mary BM6000 Prefilled Pod Kit with 10ml Refill Bottle', 'Lost Mary BM6000 Prefilled Pod Kit with 10ml Refill Bottle', 'Lost Mary', [['Flavour', 'Cherry Ice', 1]],
                ['Cherry Ice Lost Mary BM6000 Disposable Vape 10ml', 'Lost Mary', null, 'lost mary bm6000', 'disposable', null, null, null, null, null], false],
            // capitals at the end are a model
            ['same', ...$caps('CALIBURNG'), $kit('Uwell CaliburnG Pod Kit Black'), true],
            ['other', 'OXVA NeXlim Pod Kit', 'OXVA NeXlim Pod Kit - Black', 'OXVA', [['Colour', 'Black', 1]], ['OXVA NexliQ Pod Kit - Black', 'OXVA', null, 'oxva', 'pod_kit', null, 'black', null, null, null], false],
            // comes filled | people fill it ("Refill Pods" say nothing: the stores call prefilled ones so)
            ['near', 'Elf Bar ELFA Prefilled Pods', 'Elf Bar ELFA Prefilled Pods', 'Elf Bar', [['Colour', 'Black', 1]], ['Elf Bar ELFA Refillable Pods', 'Elf Bar', null, 'elf bar elfa', 'refill_pod_cartridge', null, null, null, null, null], false],
            ['same', 'IVG Pro 12 Refill Pods', 'IVG Pro 12 Classic Menthol Refill Pods | 0mg', 'IVG', [['Flavour', 'Classic Menthol', 1]],
                ['IVG Pro 12 Prefilled Pod - Classic Menthol | 0mg', 'IVG', 0, 'ivg pro 12', 'prefilled_pod', null, 'classic menthol', null, null, null], true],
        ]);
        // pods sold with coils are pods whatever word of the name the card's kind was read from
        $nord = static fn (string $name, ?string $form): array => [$name, 'Smok', null, 'smok nord', $form, null, null, null, null, null];
        foreach ([null, 'coil', 'refill_pod_cartridge'] as $form) {
            self::assertLooks([
                ['same', 'SMOK Nord Mesh Pods With Coils', 'SMOK Nord Mesh Pods With Coils 0.6ohm', 'Smok', [['Resistance', '0.6ohm', 1]], $nord('SMOK Nord Mesh Coils 0.6ohm', $form === null ? null : 'coil'), false],
                ['same', 'SMOK Nord Mesh Pods', 'SMOK Nord Mesh Pods 0.6ohm', 'Smok', [['Resistance', '0.6ohm', 1]], $nord('SMOK Nord Mesh Pods With Coils 0.6ohm', $form), true],
                ['same', 'SMOK Nord Mesh Coils', 'SMOK Nord Mesh Coils 0.6ohm', 'Smok', [['Resistance', '0.6ohm', 1]], $nord('SMOK Nord Mesh Pods With Coils 0.6ohm', $form), false],
            ]);
        }
        // pods "for" a kit are pods, also with coils
        self::assertLooks([
            ['same', 'Uwell Caliburn G2 Kit', 'Uwell Caliburn G2 Kit', 'Uwell', [], ['Uwell Replacement Pods with Coils for Caliburn G2 Kit', 'Uwell', null, 'uwell caliburn 2', 'coil', null, null, null, null, null], false],
        ]);
        // a sibling that lists the chosen value too is not proven another product
        $side = static function (array $row): array {
            $o = self::option(...$row);
            return SameItem::option($o, ItemSuggestions::card($o));
        };
        self::assertFalse(SameItem::apart($side($smok('0.8ohm', '0.8ohm')), $side(['SMOK Novo Pods', 'SMOK Novo Pods 0.8ohm/1.2ohm', 'Smok', []])));
        self::assertTrue(SameItem::apart($side($smok('0.8ohm', '0.8ohm')), $side($smok('1.2ohm', '1.2ohm'))));
        // the sentence says the whole list of the other name, not a value the option has too
        $said = static fn (array $p, array $s): array => SameItem::diff(self::compare(self::option(...$p), self::item($s)));
        self::assertSame(['values' => [['0.8ohm', '0.8ohm/1.2ohm']]], $said($smok('0.8ohm | 1.2ohm', '0.8ohm'), $novo('0.8ohm | 1.2ohm')));
        self::assertSame(['values' => [['10mg', '10mg/20mg']]], $said(['Elux Legend Nic Salt 10ml', 'Elux Legend Nic Salt 10ml - 10mg', 'Elux', [['Nicotine Strength', '10mg', 1]]],
            ['10mg Elux Legend Nic Salt 10ml (20mg | 10mg)', 'Elux', 20, 'elux legend', 'nic_salt', null, null, 10, null, null]));
    }

    public function testWordsBothSidesSayAreNotComparedLetterByLetter(): void
    {
        // Sixty words of eight letters, all alike but for two: never every word against every other one. (The fastest of five: a busy machine is not the code.)
        $words = static fn (string $letter, int $step): string => implode(' ', array_map(static fn (int $i): string => "strw{$letter}" . chr(97 + $i % 26) . chr(97 + intdiv($i + $step, 26)) . chr(97 + ($i * $step) % 26), range(0, 59)));
        $p = self::option($words('b', 3), $words('b', 3), 'Elux');
        $o = SameItem::option($p, ItemSuggestions::card($p));
        $s = SameItem::item(self::item([$words('q', 5), 'Elux', null, null, null, null, null, null, null, null]));
        $best = PHP_INT_MAX;
        for ($i = 0; $i < 5; $i++) {
            $t = hrtime(true);
            $look = SameItem::compare($o, $s)['look'];
            $best = min($best, hrtime(true) - $t);
        }
        self::assertSame(SameItem::OTHER, $look);
        self::assertLessThan(80.0, $best / 1e6, 'milliseconds');
        self::assertLooks([
            // a slip beside words both say as they stand is still found, also in a word that both say once more as it stands; a word is not spent twice
            ['same', 'Firreose 5000 salts - Bubblegum Airways Nic Salt by Firerose 5000 Salts 10ml', 'Firreose 5000 salts - Bubblegum Airways Nic Salt by Firerose 5000 Salts 10ml - 10mg', 'Firerose',
                [['Strength', '10mg', 1]], ['Firerose 5000 salts - Bubblegum Airways Nic Salt by Firerose 5000 Salts 10ml - 10mg', 'Firerose', 10, 'firerose 5000', 'nic_salt', 'salt', 'bubblegum airways', 10, null, null], true],
            ['same', 'Bubblegum Ice Nic Salt by Riot Squad 10ml', 'Bubblegum Ice Nic Salt by Riot Squad 10ml - 10mg', 'Riot Squad', [['Strength', '10mg', 1]],
                ['Bubblegun Ice Nic Salt by Riot Squad 10ml - 10mg', 'Riot Squad', 10, 'riot squad', 'nic_salt', 'salt', 'bubblegun ice', 10, null, null], true],
            ['near', 'Banana Bananna Nic Salt by Riot Squad 10ml', 'Banana Cherry Nic Salt by Riot Squad 10ml - 10mg', 'Riot Squad', [['Strength', '10mg', 1]],
                ['Banana Nic Salt by Riot Squad 10ml - 10mg', 'Riot Squad', 10, 'riot squad', 'nic_salt', 'salt', 'banana', 10, null, null], false],
        ]);
    }
}
