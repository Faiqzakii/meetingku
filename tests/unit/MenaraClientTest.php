<?php

use App\Libraries\MenaraClient;
use CodeIgniter\Test\CIUnitTestCase;

final class MenaraClientTest extends CIUnitTestCase
{
    public function testBearerStaysInHeaderAndOpaqueCursorsAreEncodedExactlyOnce(): void
    {
        $requests = [];
        $client = new MenaraClient('https://menara.example/', 'fixture', function ($url, $options) use (&$requests) {
            $requests[] = $url;
            $this->assertContains('Authorization: Bearer fixture', $options[CURLOPT_HTTPHEADER]);
            $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
            $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
            $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
            $this->assertSame(5, $options[CURLOPT_CONNECTTIMEOUT]);
            $this->assertSame(30, $options[CURLOPT_TIMEOUT]);
            $options[CURLOPT_WRITEFUNCTION](null, '{"data":[],"hasMore":false}');
            return 200;
        });
        $this->assertFalse($client('snapshot', ['afterId' => '', 'limit' => 500])['hasMore']);
        $client('snapshot', ['afterId' => 'a#b', 'limit' => 500, 'snapshotCursor' => '0+/= &']);
        $client('changes', ['since' => 'a&b', 'limit' => 500]);
        $this->assertSame([
            'https://menara.example/api/sync/v1/pegawai/snapshot?afterId=&limit=500',
            'https://menara.example/api/sync/v1/pegawai/snapshot?afterId=a%23b&limit=500&snapshotCursor=0%2B%2F%3D%20%26',
            'https://menara.example/api/sync/v1/pegawai/changes?since=a%26b&limit=500',
        ], $requests);
    }

    public function testRejectsInvalidJsonShapesBeforeReturningAPage(): void
    {
        foreach ([
            '[]',
            '{"hasMore":false}',
            '{"data":[null]}',
            '{"data":[[]]}',
            '{"data":[{"action":"DELETE"}]}',
            '{"data":[{"action":"UPDATE","pegawai":[]}]}',
            '{"data":[{"action":"UPDATE","pegawai":{"id":"private","unitKerja":"private"}}]}',
        ] as $body) {
            $client = new MenaraClient('https://menara.example', 'fixture', static function ($url, $options) use ($body) {
                $options[CURLOPT_WRITEFUNCTION](null, $body);
                return 200;
            });
            try {
                $client('changes', ['since' => 'old']);
                $this->fail('Malformed response accepted.');
            } catch (RuntimeException $error) {
                $this->assertStringNotContainsString('private', $error->getMessage());
                $this->assertStringNotContainsString('fixture', $error->getMessage());
            }
        }
    }

    public function testDoesNotExposeBodyOrAcceptRedirectAndProviderErrors(): void
    {
        foreach ([0, 200, 302, 401, 403, 503] as $status) {
            $client = new MenaraClient('https://menara.example', 'fixture', static function ($url, $options) use ($status) {
                $options[CURLOPT_WRITEFUNCTION](null, $status === 200 ? '<private>' : '{"error":"private"}');
                return $status;
            });
            try {
                $client('snapshot', ['afterId' => '', 'limit' => 500]);
                $this->fail('Unexpected response accepted.');
            } catch (RuntimeException $error) {
                $this->assertStringNotContainsString('private', $error->getMessage());
                $this->assertStringNotContainsString('fixture', $error->getMessage());
            }
        }
    }
}
