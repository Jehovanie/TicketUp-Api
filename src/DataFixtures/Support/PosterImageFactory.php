<?php

namespace App\DataFixtures\Support;

use Faker\Generator;

/**
 * Affiches factices pour les fixtures, **dessinées localement** (ext-gd) :
 * aucun téléchargement, aucune dépendance réseau, et un rendu reproductible
 * (tout l'aléa passe par le Faker à graine fixe).
 *
 * Composition abstraite à la couleur de la catégorie : dégradé diagonal,
 * cercles translucides, bandes obliques. Pas de texte : le titre est déjà
 * affiché par les applications, une affiche qui le répète induirait en erreur
 * si l'événement est renommé.
 */
final class PosterImageFactory
{
    /** Formats proposés : [largeur, hauteur, suffixe du nom de fichier]. */
    private const FORMATS = [
        [1600, 1000, 'paysage'],
        [1600, 1000, 'paysage'],
        [1080, 1350, 'portrait'], // affiche verticale : exerce l'affichage « image entière sur fond flou »
        [1200, 1200, 'carre'],
    ];

    /**
     * Écrit une image JPEG dans un fichier temporaire et retourne son chemin
     * et le nom « d'origine » à annoncer. Le fichier est à supprimer par l'appelant.
     *
     * @return array{path: string, name: string}
     */
    public function create(Generator $faker, string $hexColor, string $slug, int $number): array
    {
        [$width, $height, $format] = $faker->randomElement(self::FORMATS);
        [$r, $g, $b] = $this->rgb($hexColor);

        $image = imagecreatetruecolor($width, $height);

        // Dégradé diagonal : de la couleur de la catégorie vers une version très sombre.
        $bands = 64;
        for ($i = 0; $i < $bands; ++$i) {
            $t = $i / ($bands - 1);
            $color = imagecolorallocate(
                $image,
                (int) ($r * (1 - 0.8 * $t)),
                (int) ($g * (1 - 0.8 * $t)),
                (int) ($b * (1 - 0.8 * $t)),
            );
            $offset = (int) (($width + $height) * $i / $bands);
            $step = (int) ceil(($width + $height) / $bands) + 1;
            imagefilledpolygon($image, [
                $offset, 0,
                $offset + $step, 0,
                $offset + $step - $height, $height,
                $offset - $height, $height,
            ], $color);
        }

        // Cercles translucides, clairs ou de la couleur complémentaire.
        imagealphablending($image, true);
        for ($i = 0, $n = $faker->numberBetween(4, 8); $i < $n; ++$i) {
            $light = $faker->boolean(60);
            $color = imagecolorallocatealpha(
                $image,
                $light ? 255 : 255 - $r,
                $light ? 255 : 255 - $g,
                $light ? 255 : 255 - $b,
                $faker->numberBetween(95, 118), // 0 opaque … 127 transparent
            );
            $diameter = (int) (min($width, $height) * $faker->randomFloat(2, 0.25, 0.9));
            imagefilledellipse($image, $faker->numberBetween(0, $width), $faker->numberBetween(0, $height), $diameter, $diameter, $color);
        }

        // Quelques bandes obliques fines, pour la texture.
        imagesetthickness($image, max(2, intdiv($width, 200)));
        $stripe = imagecolorallocatealpha($image, 255, 255, 255, 112);
        for ($i = 0, $n = $faker->numberBetween(3, 6); $i < $n; ++$i) {
            $x = $faker->numberBetween(-$height, $width);
            imageline($image, $x, $height, $x + $height, 0, $stripe);
        }

        $path = tempnam(sys_get_temp_dir(), 'fixture-poster-');
        imagejpeg($image, $path, 85);

        return ['path' => $path, 'name' => sprintf('%s-%d-%s.jpg', $slug, $number, $format)];
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (!preg_match('/^[0-9a-f]{6}$/i', $hex)) {
            $hex = '0061ff';
        }

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }
}
