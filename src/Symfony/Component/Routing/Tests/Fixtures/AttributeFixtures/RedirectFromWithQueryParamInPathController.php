<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures;

use Symfony\Component\Routing\Attribute\RedirectFrom;
use Symfony\Component\Routing\Attribute\Route;

class RedirectFromWithQueryParamInPathController
{
    #[Route('/orders', name: 'order_export', requirements: ['_query' => ['format' => 'csv|xlsx']])]
    #[RedirectFrom('/old-orders/{format}')]
    public function export()
    {
    }

    #[Route('/invoices', name: 'invoice_export', requirements: ['_query' => ['format' => 'csv|xlsx', 'year' => '\d{4}']])]
    #[RedirectFrom('/old-invoices/{format}', keepQueryParams: true)]
    public function exportInvoices()
    {
    }

    #[Route('/help', name: 'help', requirements: ['_query' => ['_locale' => 'en|fr']])]
    #[RedirectFrom('/{_locale}/old-help')]
    public function help()
    {
    }

    #[Route('/reports', name: 'report_export', requirements: ['_query' => ['format' => 'csv|xlsx']])]
    #[RedirectFrom('/old-reports/{format<xlsx>}')]
    public function exportReports()
    {
    }
}
