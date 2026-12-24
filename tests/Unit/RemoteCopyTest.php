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

    /** The "PUT Object" example: a file name that needs encoding, and a header that is not one of the usual three. */
    public function testSignsAPutAsAwsDocumentsIt(): void
    {
        $authorization = RemoteCopy::authorization(
            'PUT',
            '/test%24file.text',
            [
                'Date' => 'Fri, 24 May 2013 00:00:00 GMT', 'Host' => 'examplebucket.s3.amazonaws.com',
                'x-amz-storage-class' => 'REDUCED_REDUNDANCY', 'x-amz-date' => '20130524T000000Z',
                'x-amz-content-sha256' => hash('sha256', 'Welcome to Amazon S3.'),
            ],
            hash('sha256', 'Welcome to Amazon S3.'),
            'us-east-1',
            'AKIAIOSFODNN7EXAMPLE',
            'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            1_369_353_600,
        );

        self::assertSame(
            'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,'
            . 'SignedHeaders=date;host;x-amz-content-sha256;x-amz-date;x-amz-storage-class,'
            . 'Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd',
            $authorization,
        );
    }

    /** The "GET Bucket (List Objects)" example: a query string. */
    public function testSignsAListAsAwsDocumentsIt(): void
    {
        $empty = hash('sha256', '');
        $authorization = RemoteCopy::authorization(
            'GET',
            '/',
            ['Host' => 'examplebucket.s3.amazonaws.com', 'x-amz-content-sha256' => $empty, 'x-amz-date' => '20130524T000000Z'],
            $empty,
            'us-east-1',
            'AKIAIOSFODNN7EXAMPLE',
            'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            1_369_353_600,
            'max-keys=2&prefix=J',
        );

        self::assertStringEndsWith('Signature=34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', $authorization);
    }

    public function testReadsAKeyFingerprintAsHexOrAsSshKeygenShowsIt(): void
    {
        $hex = 'abcdef0123456789abcdef0123456789abcdef01';

        self::assertSame($hex, RemoteCopy::fingerprint('AB:CD:EF:01:23:45:67:89:AB:CD:EF:01:23:45:67:89:AB:CD:EF:01'));
        self::assertSame($hex, RemoteCopy::fingerprint('SHA1:' . rtrim(base64_encode((string) hex2bin($hex)), '=')));
        self::assertSame($hex, RemoteCopy::fingerprint(base64_encode((string) hex2bin($hex))));
        self::assertSame('abc', RemoteCopy::fingerprint('abc'));
    }
}
