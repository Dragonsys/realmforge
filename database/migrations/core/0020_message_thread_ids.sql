-- Core: give a message that never got its thread id a thread of its own (#231).
-- A message was saved first and given its thread id by a second statement. A reader in between, or a request that stopped there,
-- left a row with thread_id NULL, which the thread list showed as thread 0 and no page could open. The code now saves both in one
-- transaction; this repairs the rows already stranded.

UPDATE messages SET thread_id = message_id WHERE thread_id IS NULL;
