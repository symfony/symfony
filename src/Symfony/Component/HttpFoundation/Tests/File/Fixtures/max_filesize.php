<?php

use Symfony\Component\HttpFoundation\File\UploadedFile;

require dirname(__DIR__, 3).'/File/File.php';
require dirname(__DIR__, 3).'/File/UploadedFile.php';

echo serialize(UploadedFile::getMaxFilesize());
