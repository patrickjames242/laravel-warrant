<?php

namespace Warrant\LanguageServer\Protocol;

use RuntimeException;

/**
 * A request the server understood but cannot carry out, with the reason the
 * editor shows: a rename of something that is not renamed, or to a name it
 * cannot take.
 */
final class RequestFailed extends RuntimeException
{
}
