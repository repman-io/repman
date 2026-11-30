# UPGRADE

## UPGRADE FROM 1.4.0 to 1.4.1

- `artifact` and `path` are no longer in the default `APP_ALLOWED_PACKAGE_TYPES`, and the list is now also enforced
  when a package is synchronized. If you do not set this variable yourself and have packages of these types, they
  stop synchronizing after the upgrade (already downloaded versions stay available). To keep them, set
  `APP_ALLOWED_PACKAGE_TYPES=git,github,gitlab,bitbucket,subversion,mercurial,pear,artifact,path` - only on an
  instance where everyone who can create an organization is trusted with read access to the server's files.
  If you do set the variable yourself and do not use these types, remove `artifact` and `path` from it.
- if Repman downloads packages from a host that is the server itself or a link-local address (for example a GitLab
  running next to it and reached as `localhost`), list that host in the new `APP_DOWNLOADER_ALLOWED_INTERNAL_HOSTS`
  (comma separated), otherwise these downloads are refused
- users who registered with a password and never confirmed their e-mail address can no longer sign in with GitHub,
  GitLab, Bitbucket or Buddy until they confirm it (log in with the password and resend the verification e-mail from the profile page)
- clear cache

## UPGRADE FROM 1.1.x to 1.2.x

- symfony version has been raised to `5.2`, so if you have made any custom changes, we encourage you
  to read their upgrade guide [UPGRADE-5.2.md](https://github.com/symfony/symfony/blob/master/UPGRADE-5.2.md)
- clear cache (when using docker-compose.yml, more details in [#417](https://github.com/repman-io/repman/issues/417))

## UPGRADE FROM 1.0.x to 1.1.x

- no additional steps to follow

## UPGRADE FROM 0.6.0 to 1.0.x

- no additional steps to follow

## UPGRADE FROM 0.5.0 to 0.6.0

- if you want to reduce the space taken up by packages marked as unstable you can add a new command to the cron 
  `bin/console repman:package:clear-old-dists` (check ansible role `cron` for more details)
- symfony version has been raised to `5.1`, so if you have made any custom changes, we encourage you 
  to read their upgrade guide [UPGRADE-5.1.md](https://github.com/symfony/symfony/blob/master/UPGRADE-5.1.md)

## UPGRADE FROM 0.4.0 to 0.5.0

- metadata files now will be full json files (previously it was serialized php array)
- dist file will be saved only with reference in name (to reduce storage size)
- auto upgrade is handled using migrations: [#227](https://github.com/repman-io/repman/pull/227)
