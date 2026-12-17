<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\RemoteCopy;
use PHPUnit\Framework\TestCase;

final class RemoteCopyTest extends TestCase
{
    /** The "GET Object" example of AWS's Signature Version 4 documentation for S3. */
    public function testSignsAsAwsDocumentsIt(): void
    {
        $empty = hash('sha256', '');
        $authorization = RemoteCopy::authorization(
            'GET',
            '/test.txt',
            [
                'Host' => 'examplebucket.s3.amazonaws.com', 'Range' => 'bytes=0-9',
                'x-amz-content-sha256' => $empty, 'x-amz-date' => '20130524T000000Z',
            ],
            $empty,
            'us-east-1',
            'AKIAIOSFODNN7EXAMPLE',
            'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            1_369_353_600,
        );

        self::assertSame(
            'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,'
            . 'SignedHeaders=host;range;x-amz-content-sha256;x-amz-date,'
            . 'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
            $authorization,
        );
    }
}
