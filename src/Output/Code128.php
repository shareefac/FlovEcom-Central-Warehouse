<?php

declare(strict_types=1);

namespace CW\Output;

/**
 * A line barcode, Code 128 (ISO/IEC 15417), code set B: any printable ASCII text, a check sign in it, read by every barcode scanner. The bond's
 * place labels carry one (CW-1308; docs/decisions.md BW29). The widths of its bars and gaps only: who draws it leaves QUIET light modules free at
 * each end.
 */
final class Code128
{
    /** Light modules at each end: the 10 the standard asks for. */
    public const QUIET = 10;
    /** The longest text drawn: a barcode grows with it. */
    public const MAX_TEXT = 40;
    private const START_B = 104;
    private const STOP = 106;
    /** Each sign's bar, gap, bar, gap, bar, gap (the stop has one bar more), by its value. */
    private const SIGNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    /**
     * The widths in modules of its bars and gaps in turn, a bar first and last (no light border). A text too long or not printable ASCII is a
     * programming error.
     *
     * @return list<int>
     */
    public static function widths(string $text): array
    {
        if ($text === '' || strlen($text) > self::MAX_TEXT || preg_match('/^[\x20-\x7e]+$/D', $text) !== 1) {
            throw new \InvalidArgumentException('a barcode here carries 1 to ' . self::MAX_TEXT . ' printable ASCII characters');
        }
        $signs = self::SIGNS[self::START_B];
        $check = self::START_B;
        foreach (str_split($text) as $i => $char) {
            $value = ord($char) - 32;
            $signs .= self::SIGNS[$value];
            $check += ($i + 1) * $value;
        }
        $signs .= self::SIGNS[$check % 103] . self::SIGNS[self::STOP];
        return array_map(intval(...), str_split($signs));
    }
}
