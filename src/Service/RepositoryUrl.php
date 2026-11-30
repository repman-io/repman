<?php

declare(strict_types=1);

namespace Buddy\Repman\Service;

final class RepositoryUrl
{
    /**
     * Whether the URL names a repository on another host, as opposed to a path or
     * file:// URL on the server Repman runs on - there Composer's VCS drivers would
     * read whatever the worker process can, including data of other organizations.
     */
    public static function isRemote(string $url): bool
    {
        if (preg_match('#^(https?|ssh|git|svn|ftps?|sftp|rsync|(git|svn)\+(ssh|https?))://[^/\s\-][^\s]*$#i', $url) === 1) {
            return true;
        }

        // scp-like syntax, with or without a user: git@host:vendor/repository.git or
        // host:vendor/repository.git. A single letter before the colon is a Windows
        // drive, "file:" is a local path to some tools, and "//" or ":" after the colon
        // belongs to an URL scheme or a transport helper, not to a host.
        return preg_match('#^(?!file:)([a-z0-9][a-z0-9._\-]*@)?([a-z0-9][a-z0-9._\-]+|\[[0-9a-f:.]+\]):(?!//|[\\\\:])[^\s]+$#i', $url) === 1;
    }

    /**
     * @return string|null host of a remote repository URL, null for anything else
     */
    public static function host(string $url): ?string
    {
        if (!self::isRemote($url)) {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $url) === 1) {
            $host = parse_url($url, PHP_URL_HOST);

            return is_string($host) && $host !== '' ? trim($host, '[]') : null;
        }

        return preg_match('#^(?:[^@/]+@)?(\[[0-9a-f:.]+\]|[^:/\[\]]+):#i', $url, $match) === 1 ? trim($match[1], '[]') : null;
    }
}
