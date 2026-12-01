-- 返回类型变更需先丢弃旧函数（PG 不允许 CREATE OR REPLACE 改返回类型）
DROP FUNCTION IF EXISTS xf_date(text, text[]);
DROP FUNCTION IF EXISTS xf_date(text);
DROP FUNCTION IF EXISTS xf_date(timestamp, text[]);
DROP FUNCTION IF EXISTS xf_datetime(text, text[]);
DROP FUNCTION IF EXISTS xf_datetime(text);
DROP FUNCTION IF EXISTS xf_datetime(timestamp, text[]);

-- 鲜锋 · PostgreSQL 兼容函数（把 SQLite 常用函数/语法在 PG 侧补齐）
-- 用法：php shell/pg_prepare.php  或  psql -f pg_compat.sql
-- 说明：仅在生产库 xianfeng 执行一次；重复执行安全（CREATE OR REPLACE）。

-- ---------- 时间函数：datetime('now','localtime','-600 seconds') ----------
CREATE OR REPLACE FUNCTION xf_datetime(p_base text, VARIADIC p_mod text[])
RETURNS timestamp AS $$
DECLARE
  t timestamp;
  m text;
BEGIN
  IF p_base IS NULL OR lower(btrim(p_base)) <> 'now' THEN
    BEGIN
      t := p_base::timestamp;
    EXCEPTION WHEN OTHERS THEN
      t := LOCALTIMESTAMP;
    END;
  ELSE
    t := clock_timestamp() AT TIME ZONE 'UTC';
  END IF;

  FOREACH m IN ARRAY p_mod LOOP
    m := btrim(m);
    IF lower(m) = 'localtime' THEN
      t := clock_timestamp() AT TIME ZONE 'Asia/Shanghai';
    ELSIF lower(m) = 'utc' THEN
      t := clock_timestamp() AT TIME ZONE 'UTC';
    ELSIF m ~ '^[+-]?[0-9]+(\.[0-9]+)?[[:space:]]+(second|seconds|minute|minutes|hour|hours|day|days|week|weeks|month|months|year|years)$' THEN
      t := t + m::interval;
    END IF;
  END LOOP;
  RETURN date_trunc('second', t);
END $$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION xf_datetime(p_base timestamp, VARIADIC p_mod text[])
RETURNS timestamp AS $$ SELECT xf_datetime(p_base::text, VARIADIC p_mod) $$ LANGUAGE sql;

-- ---------- 时间函数：date('now','+30 days') / date(created_at) ----------
CREATE OR REPLACE FUNCTION xf_date(p_base text, VARIADIC p_mod text[])
RETURNS text AS $$
DECLARE t timestamp; m text;
BEGIN
  t := xf_datetime(p_base, VARIADIC p_mod)::timestamp;
  RETURN to_char(t, 'YYYY-MM-DD');
END $$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION xf_date(p_base timestamp, VARIADIC p_mod text[])
RETURNS text AS $$ SELECT xf_date(p_base::text, VARIADIC p_mod) $$ LANGUAGE sql;

-- ---------- julianday() ----------
CREATE OR REPLACE FUNCTION xf_julianday(p_base text)
RETURNS double precision AS $$
DECLARE t timestamp;
BEGIN
  IF p_base IS NULL THEN RETURN NULL; END IF;
  IF lower(btrim(p_base)) = 'now' THEN
    t := clock_timestamp() AT TIME ZONE 'UTC';
  ELSIF p_base ~ '^[0-9]{9,13}$' THEN
    RETURN p_base::double precision / 86400.0 + 2440587.5;
  ELSE
    BEGIN
      t := p_base::timestamp;
    EXCEPTION WHEN OTHERS THEN
      RETURN NULL;
    END;
  END IF;
  RETURN EXTRACT(EPOCH FROM t) / 86400.0 + 2440587.5;
END $$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION xf_julianday(p_base timestamp)
RETURNS double precision AS $$ SELECT xf_julianday(p_base::text) $$ LANGUAGE sql;

-- ---------- json_extract(data_json, '$.title') ----------
CREATE OR REPLACE FUNCTION json_extract(p_json text, p_path text)
RETURNS text AS $$
DECLARE v jsonb;
BEGIN
  IF p_json IS NULL OR btrim(p_json) = '' THEN RETURN ''; END IF;
  BEGIN
    v := p_json::jsonb;
  EXCEPTION WHEN OTHERS THEN
    RETURN '';
  END;
  RETURN COALESCE(jsonb_path_query_first(v, p_path::jsonpath) #>> '{}', '');
END $$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION json_extract(p_json jsonb, p_path text)
RETURNS text AS $$
  SELECT COALESCE(jsonb_path_query_first(p_json, p_path::jsonpath) #>> '{}', '')
$$ LANGUAGE sql;

-- ---------- GROUP_CONCAT(x) ----------
CREATE OR REPLACE FUNCTION xf_array_join(p text[])
RETURNS text AS $$ SELECT COALESCE(array_to_string(p, ','), '') $$ LANGUAGE sql IMMUTABLE;

DROP AGGREGATE IF EXISTS group_concat(text);
CREATE AGGREGATE group_concat(text) (
  SFUNC = array_append,
  STYPE = text[],
  FINALFUNC = xf_array_join,
  INITCOND = '{}'
);

-- ---------- PRAGMA table_info(t) ----------
CREATE OR REPLACE FUNCTION pragma_table_info(p_table text)
RETURNS TABLE(name text, type text, notnull integer, dflt_value text, pk integer) AS $$
  SELECT
    c.column_name::text,
    c.data_type::text,
    CASE WHEN c.is_nullable = 'NO' THEN 1 ELSE 0 END,
    c.column_default::text,
    CASE WHEN EXISTS (
      SELECT 1 FROM pg_index i
      JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey)
      WHERE i.indrelid = p_table::regclass
        AND i.indisprimary
        AND a.attname = c.column_name
    ) THEN 1 ELSE 0 END
  FROM information_schema.columns c
  WHERE c.table_name = p_table
  ORDER BY c.ordinal_position
$$ LANGUAGE sql;

-- ---------- 单参数重载（PG 不会把单个 unknown 字面量自动匹配到 VARIADIC 空数组） ----------
CREATE OR REPLACE FUNCTION xf_datetime(p_base text)
RETURNS timestamp AS $$ SELECT xf_datetime(p_base, VARIADIC ARRAY[]::text[]) $$ LANGUAGE sql;

CREATE OR REPLACE FUNCTION xf_date(p_base text)
RETURNS text AS $$ SELECT xf_date(p_base, VARIADIC ARRAY[]::text[]) $$ LANGUAGE sql;

-- ---------- text 列与 xf_datetime()(timestamp) 比较的运算符 ----------
-- 说明：迁移后部分时间列是 text（flow_instances/pushed_at 等），部分是 timestamp。
--       PG 无 text↔timestamp 隐式转换（也无权创建 cast），故补专用运算符。
CREATE OR REPLACE FUNCTION xf_cmp_ge(text, timestamp) RETURNS boolean AS $$ SELECT $1::timestamp >= $2 $$ LANGUAGE sql IMMUTABLE;
CREATE OR REPLACE FUNCTION xf_cmp_gt(text, timestamp) RETURNS boolean AS $$ SELECT $1::timestamp >  $2 $$ LANGUAGE sql IMMUTABLE;
CREATE OR REPLACE FUNCTION xf_cmp_le(text, timestamp) RETURNS boolean AS $$ SELECT $1::timestamp <= $2 $$ LANGUAGE sql IMMUTABLE;
CREATE OR REPLACE FUNCTION xf_cmp_lt(text, timestamp) RETURNS boolean AS $$ SELECT $1::timestamp <  $2 $$ LANGUAGE sql IMMUTABLE;
CREATE OR REPLACE FUNCTION xf_cmp_eq(text, timestamp) RETURNS boolean AS $$ SELECT $1::timestamp =  $2 $$ LANGUAGE sql IMMUTABLE;
CREATE OR REPLACE FUNCTION xf_cmp_ne(text, timestamp) RETURNS boolean AS $$ SELECT $1::timestamp <> $2 $$ LANGUAGE sql IMMUTABLE;

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_operator o JOIN pg_namespace n ON n.oid=o.oprnamespace
                 WHERE o.oprname='>=' AND o.oprleft='text'::regtype AND o.oprright='timestamp'::regtype) THEN
    CREATE OPERATOR >= (LEFTARG=text, RIGHTARG=timestamp, FUNCTION=xf_cmp_ge);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_operator o JOIN pg_namespace n ON n.oid=o.oprnamespace
                 WHERE o.oprname='>' AND o.oprleft='text'::regtype AND o.oprright='timestamp'::regtype) THEN
    CREATE OPERATOR > (LEFTARG=text, RIGHTARG=timestamp, FUNCTION=xf_cmp_gt);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_operator o JOIN pg_namespace n ON n.oid=o.oprnamespace
                 WHERE o.oprname='<=' AND o.oprleft='text'::regtype AND o.oprright='timestamp'::regtype) THEN
    CREATE OPERATOR <= (LEFTARG=text, RIGHTARG=timestamp, FUNCTION=xf_cmp_le);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_operator o JOIN pg_namespace n ON n.oid=o.oprnamespace
                 WHERE o.oprname='<' AND o.oprleft='text'::regtype AND o.oprright='timestamp'::regtype) THEN
    CREATE OPERATOR < (LEFTARG=text, RIGHTARG=timestamp, FUNCTION=xf_cmp_lt);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_operator o JOIN pg_namespace n ON n.oid=o.oprnamespace
                 WHERE o.oprname='=' AND o.oprleft='text'::regtype AND o.oprright='timestamp'::regtype) THEN
    CREATE OPERATOR = (LEFTARG=text, RIGHTARG=timestamp, FUNCTION=xf_cmp_eq);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_operator o JOIN pg_namespace n ON n.oid=o.oprnamespace
                 WHERE o.oprname='<>' AND o.oprleft='text'::regtype AND o.oprright='timestamp'::regtype) THEN
    CREATE OPERATOR <> (LEFTARG=text, RIGHTARG=timestamp, FUNCTION=xf_cmp_ne);
  END IF;
END $$;
