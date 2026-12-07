<?php

declare(strict_types=1);

namespace App\Controller;

use App\Bundle\BundleCipher;
use App\Codes\CodeNormalizer;
use App\Config\Settings;
use App\Exception\ApiException;
use App\Exception\Conflict;
use App\Http\Body\CreateBundleBody;
use App\RateLimit\RateLimitService;
use App\Security\RequiresBundle;
use App\Store\Store;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The bundle routes of app/main.py: create_bundle and get_bundle. A bundle
 * is a sealed list of list codes behind a token; the lists are read when the
 * bundle is opened, so a deleted list is left out and an empty bundle is gone.
 */
final readonly class BundlesController
{
    /** How many codes create_bundle tries before it gives up with a 500. */
    private const CREATE_ATTEMPTS = 3;

    /** How many lists a bundle holds at least and at most (Python's MIN_BUNDLE_LISTS, MAX_BUNDLE_LISTS). */
    private const MIN_LISTS = 2;
    private const MAX_LISTS = 20;

    private const DAY = 86400;

    public function __construct(
        private Store $store,
        private RateLimitService $rates,
        private Settings $settings,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/bundles', name: 'bundle_create', methods: ['POST'])]
    public function createBundle(Request $request, CreateBundleBody $body): JsonResponse
    {
        // The codes are normalized and deduplicated in their order; a code that is not one stays as ''.
        $norms = array_keys(array_fill_keys(array_map(
            static fn (string $code): string => CodeNormalizer::normalize($code) ?? '',
            $body->codes,
        ), true));

        // The size is checked before the rate limits count the request.
        if (\count($norms) < self::MIN_LISTS || \count($norms) > self::MAX_LISTS) {
            throw ApiException::bundleSize();
        }

        $this->rates->hitBundles($request);

        // An unknown code refuses the whole bundle.
        $names = $this->store->listNames(array_values(array_map(CodeNormalizer::hashCode(...), array_filter($norms, static fn (string $code): bool => $code !== ''))));
        if (\in_array('', $norms, true) || \count($names) !== \count($norms)) {
            $this->rates->hitNotFound($request);

            throw ApiException::listNotFound();
        }

        $now = $this->clock->now()->getTimestamp();
        $expiresAt = $now + $this->settings->bundleDays * self::DAY;

        for ($attempt = 0; $attempt < self::CREATE_ATTEMPTS; ++$attempt) {
            $token = BundleCipher::generate();

            try {
                $this->store->createBundle(BundleCipher::tokenHash($token), BundleCipher::seal($token, $norms), $now, $expiresAt);
            } catch (Conflict) {
                continue;
            }

            return new JsonResponse(['token' => $token], 201);
        }

        throw ApiException::couldNotCreateBundle();
    }

    /**
     * @param list<array{code: string, name: string}> $bundle the lists of the bundle, resolved by ListContextResolver
     */
    #[RequiresBundle]
    #[Route('/bundle', name: 'bundle_get', methods: ['GET'])]
    public function getBundle(array $bundle): JsonResponse
    {
        return new JsonResponse(['lists' => $bundle]);
    }
}
