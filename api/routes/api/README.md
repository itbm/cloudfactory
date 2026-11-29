# Route files of the areas

Each area of the public API that came after release 0.1 has its own route file in this
directory, for example `storage.php`. `routes/api.php` loads each file in the `v1` prefix, in
the order of the file names, before its own routes.

A route file sets its own middleware. A route for a signed-in user uses the group `signed-in`
and the scope of the area:

```php
<?php

use App\Http\Controllers\Api\StorageBucketController;
use Illuminate\Support\Facades\Route;

Route::middleware(['signed-in', 'scope:storage'])->group(function () {
    Route::get('storage-buckets', [StorageBucketController::class, 'index']);
});
```

Describe each route in `openapi/openapi.yaml`. The test `OpenApiTest` reads all routes.
