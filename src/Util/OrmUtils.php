<?php

namespace Assegai\Orm\Util;

class OrmUtils
{
  public static function convertPropertyPathsToObject(array $paths): object
  {
    return (object)$paths;
  }

  /**
   * @deprecated Since 0.11.x; use convertPropertyPathsToObject(). Scheduled for removal in 0.13.0.
   */
  public static function propertyPathsToTruthyObject(array $paths): object
  {
    return self::convertPropertyPathsToObject($paths);
  }
}
