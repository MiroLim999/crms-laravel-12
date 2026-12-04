<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Search words kept out of the address bar.
 *
 * A search is often a person's name, and the browser keeps every address in its
 * history, signed out or not. So the address carries `s`, the words encrypted
 * with the app key, instead of `q`: Back, the page links and the filters work
 * as before, and the history shows nothing readable. Search forms POST the
 * words; an address that still has `q` (typed, or an old bookmark) is
 * redirected to the sealed one.
 */
final class SealedSearch
{
    public const PARAM = 's';

    /**
     * The same address parameters with the words sealed, and empty ones left out.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    public static function address(array $parameters): array
    {
        unset($parameters['_token'], $parameters[self::PARAM]);

        // Only text is sealed: ?q[]=x stays, for the page to say it is not a search.
        if (is_string($parameters['q'] ?? null)) {
            $words = trim($parameters['q']);
            unset($parameters['q']);
            if ($words !== '') {
                $parameters[self::PARAM] = Crypt::encryptString($words);
            }
        }

        return array_filter($parameters, fn ($value) => $value !== null && $value !== '');
    }

    /**
     * The request's input with the sealed words back under `q`, for validation.
     * A code that cannot be opened (cut short, or from another app key) is no
     * search at all.
     *
     * @return array<string, mixed>
     */
    public static function input(Request $request): array
    {
        $input = $request->except(self::PARAM);
        $sealed = $request->query(self::PARAM);

        if (is_string($sealed)) {
            try {
                $input['q'] = Crypt::decryptString($sealed);
            } catch (DecryptException) {
                // Nothing to search for.
            }
        }

        return $input;
    }
}
