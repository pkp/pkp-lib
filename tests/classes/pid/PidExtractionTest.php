<?php

/**
 * @file tests/classes/pid/PidExtractionTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PidExtractionTest
 *
 * @ingroup tests_classes_pid
 *
 * @see \PKP\pid\BasePid
 *
 * @brief Test extracting PIDs from reference text and removing their prefixes.
 */

namespace PKP\tests\classes\pid;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\pid\Ark;
use PKP\pid\Arxiv;
use PKP\pid\BasePid;
use PKP\pid\Doi;
use PKP\pid\Handle;
use PKP\pid\Orcid;
use PKP\pid\Pmid;
use PKP\pid\Purl;
use PKP\pid\Url;
use PKP\pid\Urn;
use PKP\tests\PKPTestCase;

#[CoversClass(BasePid::class)]
class PidExtractionTest extends PKPTestCase
{
    public static function extractFromStringDataProvider(): array
    {
        return [
            [Doi::class, 'Smith J. Title. 2020. https://doi.org/10.1234/abc.123', '10.1234/abc.123'],
            [Doi::class, 'Smith J. Title. 2020. https://dx.doi.org/10.1234/abc', '10.1234/abc'],
            [Doi::class, 'Smith J. Title. 2020. http://dx.doi.org/10.1234/abc', '10.1234/abc'],
            [Doi::class, 'Smith J. Title. 2020. https://www.doi.org/10.1234/abc', '10.1234/abc'],
            [Doi::class, 'Smith J. Title. doi:10.1234/abc, 2020', '10.1234/abc'],
            [Doi::class, 'Smith J. Title. doi: 10.1234/abc;', '10.1234/abc'],
            [Doi::class, 'Smith J. Title (doi:10.1234/abc).', '10.1234/abc'],
            [Doi::class, 'Smith J. Title (https://doi.org/10.1234/(abc)def).', '10.1234/(abc)def'],
            [Doi::class, 'Smith J. Title [doi:10.1234/abc].', '10.1234/abc'],
            [Doi::class, 'Smith J. Title [see (doi:10.1234/abc)].', '10.1234/abc'],
            [Doi::class, 'Smith J. Title. doi:10.1234/a[1]', '10.1234/a[1]'],
            [Doi::class, 'Smith J. Title. https://doi.org/10.1002/%28SICI%291097-0258', '10.1002/(SICI)1097-0258'],
            [Doi::class, 'Smith J. Title. https://doi.org/10.1002/(SICI)1097-0258(19980815/30)17:15/16%3C1661::AID-SIM968%3E3.0.CO;2-2.', '10.1002/(SICI)1097-0258(19980815/30)17:15/16<1661::AID-SIM968>3.0.CO;2-2'],
            [Doi::class, 'Smith J. Title (https://doi.org/10.1175/1520-0469(1963)020%3C0130:DNF%3E2.0.CO;2), 1963.', '10.1175/1520-0469(1963)020<0130:DNF>2.0.CO;2'],
            [Doi::class, 'Smith J. Title. https://doi.org/10.1002%2Fsim.4780.', '10.1002/sim.4780'],
            // Old DOIs written with "<" and ">", which otherwise are HTML.
            [Doi::class, 'Lorenz EN. Title. doi:10.1175/1520-0469(1963)020<0130:DNF>2.0.CO;2', '10.1175/1520-0469(1963)020<0130:DNF>2.0.CO;2'],
            [Doi::class, 'Lorenz EN. Title (https://doi.org/10.1175/1520-0469(1963)020<0130:DNF>2.0.CO;2).', '10.1175/1520-0469(1963)020<0130:DNF>2.0.CO;2'],
            [Doi::class, 'Smith J. Title. doi:10.1002/(SICI)1097-0258(19980815/30)17:15/16<1661::AID-SIM968>3.0.CO;2-2', '10.1002/(SICI)1097-0258(19980815/30)17:15/16<1661::AID-SIM968>3.0.CO;2-2'],
            [Doi::class, 'Kaplan S. Title. doi:10.1002/1097-0142(197704)39:4+<::aid-cncr2820390801>3.0.co;2-3', '10.1002/1097-0142(197704)39:4+<::aid-cncr2820390801>3.0.co;2-3'],
            [Doi::class, 'Kaplan S. Title (https://doi.org/10.1002/1097-0142(197704)39:4+<::aid-cncr2820390801>3.0.co;2-3).', '10.1002/1097-0142(197704)39:4+<::aid-cncr2820390801>3.0.co;2-3'],
            [Doi::class, 'Smith J. Title. <a href="https://doi.org/10.1234/abc">https://doi.org/10.1234/abc</a>', '10.1234/abc'],
            [Doi::class, 'Smith J. Title. <i>doi:10.1234/abc</i>', '10.1234/abc'],
            [Doi::class, 'Smith J. Title. doi:10.1234/abc<o:p></o:p>', '10.1234/abc'],
            // Only links are percent-encoded, and only a valid DOI is decoded.
            [Doi::class, 'Smith J. Title. doi:10.1002%2Fsim.4780', ''],
            [Doi::class, 'Smith J. Title. https://doi.org/10.1002%2Fa%20b', ''],
            [Doi::class, 'Smith J. Title. https://doi.org/10.1234/abc%3Cb%3E', '10.1234/abc%3Cb%3E'],
            [Doi::class, 'Smith J. Title. doi:10.1234/a%28b', '10.1234/a%28b'],
            [Doi::class, 'Smith J. Title. https://doi.org/10.1234/a%20b', '10.1234/a%20b'],
            [Doi::class, 'Smith J. Title. https://doi.org/10.1234/caf%E9', '10.1234/caf%E9'],
            [Doi::class, 'Smith J. Title. doi:10.1000/jdoi.2020.5', '10.1000/jdoi.2020.5'],
            [Doi::class, 'Smith J. Title. 10.1234/abc.', ''],
            [Arxiv::class, 'Doe J. Attention. arXiv:2101.12345v2 [cs.CL].', '2101.12345v2'],
            [Arxiv::class, 'Doe J. Attention. https://arxiv.org/abs/hep-th/9901001v1.', 'hep-th/9901001v1'],
            [Arxiv::class, 'Doe J. Attention. arXiv:2101.12345 vol 2', '2101.12345'],
            [Handle::class, 'Report. hdl:10419/12345. Accessed 2020-01-01.', '10419/12345'],
            [Handle::class, 'Report. https://hdl.handle.net/10419/12345, 2020.', '10419/12345'],
            [Handle::class, 'Report [hdl:10419/12345].', '10419/12345'],
            [Ark::class, 'Map. ark:/12345/abc123, accessed 2020.', 'ark:/12345/abc123'],
            [Urn::class, 'Thesis. urn:nbn:de:101:1-2019072802401757702913, 2019.', 'urn:nbn:de:101:1-2019072802401757702913'],
            [Url::class, 'See https://example.org/docs/.', 'https://example.org/docs/'],
            [Url::class, 'See https://example.org/docs.', 'https://example.org/docs'],
        ];
    }

    #[DataProvider('extractFromStringDataProvider')]
    public function testExtractFromString(string $pidClass, string $string, string $expected): void
    {
        self::assertSame($expected, $pidClass::extractFromString($string));
    }

    public static function removePrefixDataProvider(): array
    {
        return [
            [Doi::class, '10.1000/jdoi.2020.5', '10.1000/jdoi.2020.5'],
            [Doi::class, 'doi: 10.1234/abc', '10.1234/abc'],
            [Doi::class, 'http://doi.org/10.1234/abc', '10.1234/abc'],
            [Doi::class, 'https://www.doi.org/10.1234/abc', '10.1234/abc'],
            [Handle::class, '10419/hdlfoo', '10419/hdlfoo'],
            [Handle::class, 'hdl:10419/hdlfoo', '10419/hdlfoo'],
            [Arxiv::class, 'arxiv:2101.12345v2', '2101.12345v2'],
            [Pmid::class, 'PMID12345678', '12345678'],
            [Orcid::class, 'http://orcid.org/0000-0002-1694-233X', '0000-0002-1694-233X'],
            [Url::class, 'http://example.com/path?query=1', 'http://example.com/path?query=1'],
            [Purl::class, 'http://purl.org/dc/elements/1.1/', 'http://purl.org/dc/elements/1.1/'],
        ];
    }

    #[DataProvider('removePrefixDataProvider')]
    public function testRemovePrefix(string $pidClass, string $string, string $expected): void
    {
        self::assertSame($expected, $pidClass::removePrefix($string));
    }
}
