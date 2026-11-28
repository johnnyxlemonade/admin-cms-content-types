<?php

declare(strict_types=1);

/*
 * This file is part of the Lemonade Framework.
 *
 * (c) Jan Mudrak <honzamudrak@gmail.com>
 *
 * This source file is licensed under the Apache License, Version 2.0.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Lemonade\Cms\ContentTypes\Models;

use Lemonade\Admin\DataGrid\Query\DataGridQuery;
use Lemonade\Admin\DataGrid\Query\QueryPage;
use Lemonade\Framework\Database\Model;
use Lemonade\Framework\Database\QueryBuilder;

final class ContentTypeModel extends Model
{
    protected string $table = 'cms_content_type';

    /**
     * @return QueryPage<array{id:int,code:string,name:string,sort_order:int,enabled:int,deleted_at:string|null}>
     */
    public function listForDataGrid(DataGridQuery $query): QueryPage
    {
        $sorts = ['name' => 'name', 'code' => 'code', 'sortOrder' => 'sort_order'];
        $sort = $sorts[$query->sortKey()] ?? 'sort_order';
        /**
         * @var list<array{id:int,code:string,name:string,sort_order:int,enabled:int,deleted_at:string|null}> $rows
         */
        $rows = $this->filtered($query->search(), $query->filter('status'))
            ->select(['id', 'code', 'name', 'sort_order', 'enabled', 'deleted_at'])
            ->orderBy($sort, $query->sortDirection() === 'desc' ? 'DESC' : 'ASC')
            ->orderBy('id', 'ASC')
            ->limit($query->pageSize(), ($query->page() - 1) * $query->pageSize())
            ->getArray();

        return new QueryPage(
            $rows,
            $query->page(),
            $query->pageSize(),
            $this->filtered($query->search(), $query->filter('status'))->countAllResults(),
        );
    }

    private function filtered(string $search, ?string $status): QueryBuilder
    {
        $builder = $status === 'deleted'
            ? $this->query()->whereNotNull('deleted_at')
            : $this->query()->where('deleted_at', null);
        $search = trim($search);
        if ($search !== '') {
            $builder = $builder->whereRaw('(name LIKE ? OR code LIKE ?)', ['%' . $search . '%', '%' . $search . '%']);
        }

        return $builder;
    }
}
