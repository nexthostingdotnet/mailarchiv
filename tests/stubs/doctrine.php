<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

// Platzhalter für die Doctrine-Konstanten in OCP\DB\QueryBuilder\IQueryBuilder – nur für Unit-Tests.

namespace Doctrine\DBAL {
	final class ParameterType {
		public const NULL = 0;
		public const INTEGER = 1;
		public const STRING = 2;
		public const LARGE_OBJECT = 3;
		public const BOOLEAN = 5;
		public const BINARY = 16;
		public const ASCII = 17;
	}

	final class ArrayParameterType {
		public const INTEGER = 101;
		public const STRING = 102;
		public const ASCII = 117;
		public const BINARY = 116;
	}

	interface Connection {
	}
}

namespace Doctrine\DBAL\Query\Expression {
	// Für Attrappen von OCP\DB\QueryBuilder\IExpressionBuilder (Konstanten EQ … GTE)
	final class ExpressionBuilder {
		public const EQ = '=';
		public const NEQ = '<>';
		public const LT = '<';
		public const LTE = '<=';
		public const GT = '>';
		public const GTE = '>=';
	}
}

namespace Doctrine\DBAL\Types {
	final class Types {
		public const BOOLEAN = 'boolean';
		public const DATE_MUTABLE = 'date';
		public const DATE_IMMUTABLE = 'date_immutable';
		public const DATETIME_MUTABLE = 'datetime';
		public const DATETIME_IMMUTABLE = 'datetime_immutable';
		public const DATETIMETZ_MUTABLE = 'datetimetz';
		public const DATETIMETZ_IMMUTABLE = 'datetimetz_immutable';
		public const TIME_MUTABLE = 'time';
		public const TIME_IMMUTABLE = 'time_immutable';
		public const JSON = 'json';
		public const BIGINT = 'bigint';
		public const INTEGER = 'integer';
		public const STRING = 'string';
		public const TEXT = 'text';
		public const BLOB = 'blob';
		public const SMALLINT = 'smallint';
		public const FLOAT = 'float';
		public const DECIMAL = 'decimal';
		public const BINARY = 'binary';
		public const GUID = 'guid';
	}
}
