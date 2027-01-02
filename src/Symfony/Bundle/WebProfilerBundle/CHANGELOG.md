CHANGELOG
=========

8.3
---

 * Add an "Outbound Webhooks" panel
 * Show the type extensions applied to each form in the Form panel
 * Allow selecting multiple HTTP methods in the profiler search form
 * Add a Theme tab to the Form panel, listing the candidate blocks of each form part, the block rendered and the template defining it
 * Show the prototype of collections in the Form panel
 * Add an "Inbound Webhooks" panel
 * Open the profiler in an iframe overlay from the web debug toolbar
 * Link the controller or command class to its own file when its method is defined in a parent class or a trait

8.2
---

 * Resolve env vars at compile time in bundle options used to build the container
 * Capture AJAX requests started before the web debug toolbar loads
 * Add dump indicator to profiler list view for profiles with dumped content
 * Log the profiler URL of each request at debug level on the `profiler` channel
 * Add a Key Management panel
 * Display the duration and the transferred sizes of each request in the HTTP Client panel
 * Show the descriptions of workflows, places and transitions in the Workflow panel

8.1
---

 * Forward the CSP nonce to `DumpDataCollector` instead of disabling CSP when `dump()` is used
 * Add console command value resolvers durations to Performances panel
 * Add error indicator to profiler list view for profiles with errors
 * Add cURL copy paste button in the Request/Response tab
 * Add support for streamed responses in the debug toolbar

8.0
---

 * Remove `profiler.xml` and `wdt.xml` routing configuration files (use their PHP equivalent instead)

7.4
---

 * Add support for the `QUERY` HTTP method in the profiler
 * Add support for Server-Sent Events / `EventSource` requests in the debug toolbar
 * Add support for displaying the application runner class

7.3
---

 * Add `profiler.php` and `wdt.php` routing configuration files (use them instead of their XML equivalent)

   Before:

   ```yaml
   when@dev:
       web_profiler_wdt:
           resource: '@WebProfilerBundle/Resources/config/routing/wdt.xml'
           prefix: /_wdt

      web_profiler_profiler:
          resource: '@WebProfilerBundle/Resources/config/routing/profiler.xml'
          prefix: /_profiler
   ```

   After:

   ```yaml
   when@dev:
       web_profiler_wdt:
           resource: '@WebProfilerBundle/Resources/config/routing/wdt.php'
           prefix: /_wdt

       web_profiler_profiler:
           resource: '@WebProfilerBundle/Resources/config/routing/profiler.php'
           prefix: /_profiler
   ```

 * Add `ajax_replace` option for replacing toolbar on AJAX requests

7.2
---

 * Add support for displaying profiles of multiple serializer instances

7.1
---

 * Set `XDEBUG_IGNORE` query parameter when sending toolbar XHR

6.4
---

 * Add console commands to the profiler

6.3
---

 * Add a "role=img" and an explicit title in the .svg file used by the web debug toolbar
   to improve accessibility with screen readers for blind users
 * Add a clickable link to the entry view twig file in the toolbar

6.1
---

 * Add a download link in mailer profiler for email attachments

5.4
---

 * Add a "preview" tab in mailer profiler for HTML email

5.2.0
-----

 * added session usage

5.0.0
-----

 * removed the `ExceptionController`, use `ExceptionPanelController` instead
 * removed the `TemplateManager::templateExists()` method

4.4.0
-----

 * added support for the Mailer component
 * added support for the HttpClient component
 * added button to clear the ajax request tab
 * deprecated the `ExceptionController::templateExists()` method
 * deprecated the `TemplateManager::templateExists()` method
 * deprecated the `ExceptionController` in favor of `ExceptionPanelController`
 * marked all classes of the WebProfilerBundle as internal
 * added a section with the stamps of a message after it is dispatched in the Messenger panel

4.3.0
-----

 * Replaced the canvas performance graph renderer with an SVG renderer

4.1.0
-----

 * added information about orphaned events
 * made the toolbar auto-update with info from ajax responses when they set the
   `Symfony-Debug-Toolbar-Replace header` to `1`

4.0.0
-----

 * removed the `WebProfilerExtension::dumpValue()` method
 * removed the `getTemplates()` method of the `TemplateManager` class in favor of the ``getNames()`` method
 * removed the `web_profiler.position` config option and the
   `web_profiler.debug_toolbar.position` container parameter

3.4.0
-----

 * Deprecated the `web_profiler.position` config option (in 4.0 version the toolbar
   will always be displayed at the bottom) and the `web_profiler.debug_toolbar.position`
   container parameter.

3.1.0
-----

 * added information about redirected and forwarded requests to the profiler

3.0.0
-----

 * removed profiler:import and profiler:export commands

2.8.0
-----

 * deprecated profiler:import and profiler:export commands

2.7.0
-----

 * [BC BREAK] if you are using a DB to store profiles, the table must be dropped
 * added the HTTP status code to profiles

2.3.0
-----

 * draw retina canvas if devicePixelRatio is bigger than 1

2.1.0
-----

 * deprecated the verbose setting (not relevant anymore)
 * [BC BREAK] You must clear old profiles after upgrading to 2.1 (don't forget
   to remove the table if you are using a DB)
 * added support for the request method
 * added a routing panel
 * added a timeline panel
 * The toolbar position can now be configured via the `position` option (can
   be `top` or `bottom`)
