<?php

namespace App\Tests\Functional\Event;

use App\Entity\Category;
use App\Entity\Event;
use App\Entity\EventImage;
use App\Entity\Location;
use App\Entity\Organizer;
use App\Entity\User;
use App\Service\Event\EventImages;
use App\Service\Storage\FileStorage;
use App\Tests\Support\ApiTestCase;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST /api/events : création avec 0 à 3 images (multipart), membre de
 * l'organisation requis, tout ou rien.
 *
 * Le stockage est en mémoire en environnement de test (flysystem.yaml).
 */
final class CreateEventImagesApiTest extends ApiTestCase
{
    private User $member;
    private User $stranger;
    private Organizer $organizer;
    private Category $category;
    private Location $location;

    /** @var list<string> fichiers temporaires à supprimer */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->member = $this->data->user();
        $this->stranger = $this->data->user();
        $this->organizer = $this->data->organizer('Tech', $this->member);
        $this->category = $this->data->category();
        $this->location = $this->data->location(300);
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->tmpFiles, 'is_file'));
        parent::tearDown();
    }

    private function body(): array
    {
        return [
            'title' => 'Festival',
            'description' => 'Trois jours de musique.',
            'startedAt' => '2027-03-01T18:00:00+03:00',
            'endAt' => '2027-03-01T23:00:00+03:00',
            'organizer' => ['id' => $this->organizer->getId()],
            'category' => ['id' => $this->category->getId()],
            'location' => ['id' => $this->location->getId()],
            'ticket_type' => [['name' => 'Standard', 'prix' => 10000, 'quantite_max' => 50]],
        ];
    }

    /** @param list<UploadedFile> $images */
    private function create(array $images, ?User $as, ?string $data = null): Response
    {
        return $this->multipart(
            'POST',
            '/api/events',
            ['data' => $data ?? json_encode($this->body())],
            [] === $images ? [] : ['images' => $images],
            $as,
        );
    }

    private function png(string $name = 'affiche.png', int $padTo = 0, int $width = 2, int $height = 2): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();

        return $this->file($name, $bytes . str_repeat("\0", max(0, $padTo - strlen($bytes))), 'image/png');
    }

    private function file(string $name, string $contents, string $clientType): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'evtimg');
        file_put_contents($path, $contents);
        $this->tmpFiles[] = $path;

        return new UploadedFile($path, $name, $clientType, null, true);
    }

    private function storage(): FileStorage
    {
        return static::getContainer()->get(FileStorage::class);
    }

    private function eventCount(): int
    {
        return $this->fetchInt('SELECT COUNT(*) FROM event');
    }

    // ------------------------------------------------------------------ Succès

    public function testJsonWithoutImagesStillWorks(): void
    {
        $response = $this->request('POST', '/api/events', $this->body(), $this->member);

        $body = $this->assertEnvelope($response, 201);
        self::assertSame('Festival', $body['data']['title']);
        self::assertSame([], $body['data']['images']);
        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM event_image'));
    }

    public function testMultipartWithoutImagesIsAccepted(): void
    {
        $body = $this->assertEnvelope($this->create([], $this->member), 201);

        self::assertSame([], $body['data']['images']);
        self::assertSame(1, $this->eventCount());
    }

    public function testThreeImagesAreStoredUnderTheEventId(): void
    {
        $response = $this->create([$this->png('a.png'), $this->png('b.png'), $this->png('c.png')], $this->member);

        $body = $this->assertEnvelope($response, 201);
        $id = $body['data']['id'];
        $images = $body['data']['images'];

        $originals = $this->db()->fetchFirstColumn('SELECT storage_key FROM event_image WHERE event_id = ? ORDER BY position', [$id]);

        self::assertCount(3, $images);
        foreach (['a', 'b', 'c'] as $i => $name) {
            self::assertSame($i, $images[$i]['position']);
            self::assertSame("$name.png", $images[$i]['originalName']);
            self::assertMatchesRegularExpression("#^events/$id/[0-9a-f-]{36}-$name\\.png$#", $originals[$i], 'ordre d’envoi conservé');

            // La réponse de création porte la version « medium », chemin sans hôte.
            self::assertSame('medium', $images[$i]['variant']);
            $mediumKey = substr($originals[$i], 0, -4) . '/medium.webp';
            self::assertSame('/' . $_ENV['S3_BUCKET'] . '/' . $mediumKey, $images[$i]['path']);
            self::assertSame([2, 2], [$images[$i]['width'], $images[$i]['height']], 'jamais agrandie');

            // L'original n'est jamais exposé…
            foreach (['key', 'url', 'mimeType', 'size'] as $hidden) {
                self::assertArrayNotHasKey($hidden, $images[$i]);
            }
            // … mais il est conservé, à côté de ses trois versions WebP.
            self::assertTrue($this->storage()->exists($originals[$i]));
            foreach (['thumbnail', 'medium', 'large'] as $variant) {
                $key = substr($originals[$i], 0, -4) . "/$variant.webp";
                self::assertTrue($this->storage()->exists($key), $key);
                self::assertSame('image/webp', (new \finfo(FILEINFO_MIME_TYPE))->buffer($this->storage()->read($key)));
            }
        }
    }

    public function testVariantsAreResizedToTheirFrame(): void
    {
        // 2000 × 1000 : la miniature est recadrée en carré, les autres tiennent dans leur cadre.
        $body = $this->assertEnvelope($this->create([$this->png('large.png', 0, 2000, 1000)], $this->member), 201);
        $variants = $this->db()->fetchOne('SELECT variants FROM event_image WHERE event_id = ?', [$body['data']['id']]);
        $variants = json_decode($variants, true);

        self::assertSame([150, 150], [$variants['thumbnail']['width'], $variants['thumbnail']['height']]);
        self::assertSame([800, 400], [$variants['medium']['width'], $variants['medium']['height']]);
        self::assertSame([1600, 800], [$variants['large']['width'], $variants['large']['height']]);
        self::assertSame([800, 400], [$body['data']['images'][0]['width'], $body['data']['images'][0]['height']]);
    }

    public function testEventDetailsReturnAllImages(): void
    {
        $created = $this->assertEnvelope($this->create([$this->png('a.png'), $this->png('b.png'), $this->png('c.png')], $this->member), 201);

        $details = $this->assertEnvelope($this->request('GET', '/api/events/' . $created['data']['id']), 200);

        self::assertSame(array_column($created['data']['images'], 'id'), array_column($details['data']['images'], 'id'));
        self::assertSame([0, 1, 2], array_column($details['data']['images'], 'position'));
        self::assertSame(['medium', 'medium', 'medium'], array_column($details['data']['images'], 'variant'));
        foreach ($details['data']['images'] as $image) {
            self::assertStringEndsWith('/medium.webp', $image['path']);
        }
    }

    // ----------------------------------------------------------------- Refus

    public function testFourImagesAreRefusedAndNothingIsCreated(): void
    {
        $response = $this->create([$this->png(), $this->png(), $this->png(), $this->png()], $this->member);

        $body = $this->assertEnvelope($response, 400);
        self::assertStringContainsString('au plus 3 images', $body['message']);
        self::assertSame(0, $this->eventCount());
    }

    public function testNonImageFileIsRefusedEvenWithImageExtension(): void
    {
        $fake = $this->file('virus.png', "<?php echo 'hello';", 'image/png');

        $body = $this->assertEnvelope($this->create([$this->png(), $fake], $this->member), 400);

        self::assertStringContainsString('virus.png', $body['message']);
        self::assertSame(0, $this->eventCount());
    }

    public function testTruncatedImageIsRefused(): void
    {
        // En-tête PNG valide (type et dimensions lisibles), données coupées : GD ne peut pas la décoder.
        $bytes = (string) file_get_contents($this->png('a.png', 0, 50, 50)->getPathname());
        $broken = $this->file('coupee.png', substr($bytes, 0, 40), 'image/png');

        $body = $this->assertEnvelope($this->create([$broken], $this->member), 400);

        self::assertStringContainsString('coupee.png', $body['message']);
        self::assertSame(0, $this->eventCount());
        self::assertSame([], $this->storage()->listKeys('events'));
    }

    public function testImageWithTooManyPixelsIsRefusedBeforeDecoding(): void
    {
        // PNG de 1 × 1 dont l'en-tête annonce 10 000 × 5 000 (50 Mpx) : refusé sur l'en-tête seul.
        $bytes = (string) file_get_contents($this->png('a.png', 0, 1, 1)->getPathname());
        $bytes = substr_replace($bytes, pack('NN', 10000, 5000), 16, 8);

        $body = $this->assertEnvelope($this->create([$this->file('geante.png', $bytes, 'image/png')], $this->member), 400);

        self::assertStringContainsString('10000 × 5000', $body['message']);
        self::assertSame(0, $this->eventCount());
    }

    public function testTooLargeImageIsRefused(): void
    {
        $big = $this->png('enorme.png', EventImages::MAX_SIZE + 1);

        $body = $this->assertEnvelope($this->create([$big], $this->member), 400);

        self::assertStringContainsString('5 Mo', $body['message']);
        self::assertSame(0, $this->eventCount());
    }

    public function testInvalidDataFieldIsRefused(): void
    {
        $this->assertEnvelope($this->create([], $this->member, '{pas du json'), 400);
        self::assertSame(0, $this->eventCount());
    }

    // ----------------------------------------------------------------- Droits

    public function testAnonymousCannotCreate(): void
    {
        self::assertStatus(401, $this->create([$this->png()], null));
        self::assertSame(0, $this->eventCount());
    }

    public function testNonMemberCannotCreateNorUpload(): void
    {
        $body = $this->assertEnvelope($this->create([$this->png()], $this->stranger), 403);

        self::assertStringContainsString('membre', $body['message']);
        self::assertSame(0, $this->eventCount());
        self::assertSame([], $this->storage()->listKeys('events'));
    }

    /**
     * Événement publié avec 3 images, créé directement (les listes publiques,
     * la recherche et la catégorie ne montrent que les événements publiés).
     */
    private function publishedEventWithThreeImages(): Event
    {
        $event = $this->data->event($this->organizer);
        $event->setCategory($this->category);
        foreach (['a', 'b', 'c'] as $name) {
            $image = new EventImage("events/x/$name.png", "$name.png", 'image/png', 10);
            $image->setVariants(self::variantsOf("events/x/$name"));
            $event->addImage($image);
        }

        return $this->data->save($event);
    }

    private static function variantsOf(string $base): array
    {
        return [
            'thumbnail' => ['key' => "$base/thumbnail.webp", 'width' => 150, 'height' => 150],
            'medium' => ['key' => "$base/medium.webp", 'width' => 800, 'height' => 600],
            'large' => ['key' => "$base/large.webp", 'width' => 1600, 'height' => 1200],
        ];
    }

    /** @param list<array> $items */
    private static function assertOnlyMainImage(array $items, string $where): void
    {
        self::assertNotEmpty($items, $where);
        foreach ($items as $item) {
            self::assertCount(1, $item['images'], "$where : au plus une image");
            self::assertSame(0, $item['images'][0]['position'], "$where : l'image principale");
            self::assertSame('thumbnail', $item['images'][0]['variant'], "$where : la miniature");
            self::assertSame('/' . $_ENV['S3_BUCKET'] . '/events/x/a/thumbnail.webp', $item['images'][0]['path'], $where);
            self::assertSame([150, 150], [$item['images'][0]['width'], $item['images'][0]['height']], $where);
        }
    }

    public function testListsReturnOnlyTheMainImage(): void
    {
        $this->publishedEventWithThreeImages();

        $public = $this->assertEnvelope($this->request('GET', '/api/events'), 200);
        self::assertOnlyMainImage($public['data']['items'], '/api/events');

        $mine = $this->assertEnvelope($this->request('GET', '/api/events/me', null, $this->member), 200);
        self::assertOnlyMainImage($mine['data']['items'], '/api/events/me');

        $search = $this->assertEnvelope($this->request('GET', '/api/events/search?title=' . urlencode('Événement')), 200);
        self::assertOnlyMainImage($search['data']['items'], '/api/events/search');

        $byCategory = $this->json($this->request('GET', '/api/events/category/' . $this->category->getId()));
        self::assertOnlyMainImage($byCategory, '/api/events/category/{id}');
    }

    public function testDetailsCanAskForAnotherVariant(): void
    {
        $event = $this->publishedEventWithThreeImages();
        $url = '/api/events/' . $event->getId();

        foreach (['large' => [1600, 1200], 'thumbnail' => [150, 150], 'medium' => [800, 600]] as $variant => $size) {
            $images = $this->assertEnvelope($this->request('GET', "$url?imageVariant=$variant"), 200)['data']['images'];

            self::assertCount(3, $images, "$variant : toujours toutes les images");
            self::assertSame([$variant], array_unique(array_column($images, 'variant')));
            self::assertStringEndsWith("/a/$variant.webp", $images[0]['path']);
            self::assertSame($size, [$images[0]['width'], $images[0]['height']]);
        }

        $body = $this->assertEnvelope($this->request('GET', "$url?imageVariant=original"), 400);
        self::assertStringContainsString('imageVariant', $body['message']);
    }

    public function testImageWithoutVariantsIsNotExposed(): void
    {
        // Image envoyée avant les versions (app:event-images:variants pas encore passé).
        $event = $this->data->event($this->organizer);
        $event->addImage(new EventImage('events/x/ancienne.jpg', 'ancienne.jpg', 'image/jpeg', 10));
        $this->data->save($event);

        $details = $this->assertEnvelope($this->request('GET', '/api/events/' . $event->getId()), 200);

        self::assertSame([], $details['data']['images'], 'jamais l’original à la place');
    }

    public function testListsReturnNoImageForAnEventWithoutImages(): void
    {
        $this->data->event($this->organizer);

        $list = $this->assertEnvelope($this->request('GET', '/api/events'), 200);

        self::assertSame([], $list['data']['items'][0]['images']);
    }

    // -------------------------------------------------------- Tout ou rien

    public function testStorageFailureRollsBackAndCleansUploadedImages(): void
    {
        // Le 1er envoi réussit, le 2e échoue : le 1er doit être supprimé.
        $adapter = new class extends InMemoryFilesystemAdapter {
            private int $writes = 0;

            public function writeStream(string $path, $contents, Config $config): void
            {
                if (++$this->writes > 1) {
                    throw UnableToWriteFile::atLocation($path, 'MinIO injoignable');
                }
                parent::writeStream($path, $contents, $config);
            }
        };
        static::getContainer()->set(FileStorage::class, $storage = new FileStorage(new Filesystem($adapter)));

        $response = $this->create([$this->png('a.png'), $this->png('b.png')], $this->member);

        $this->assertEnvelope($response, 503);
        self::assertSame(0, $this->eventCount());
        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM event_image'));
        self::assertSame([], $storage->listKeys('events'));
    }
}
