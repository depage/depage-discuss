<?php
/**
 * @file    Thread.php
 *
 * description
 *
 * copyright (c) 2017 Frank Hellenkamp [jonas@depage.net]
 *
 * @author    Frank Hellenkamp [jonas@depage.net]
 */

namespace Depage\Discuss;

/**
 * @brief Thread
 * Class Thread
 */
class Thread extends \Depage\Entity\Entity
{
    use Traits\Votes;

    // {{{ variables
    /**
     * @brief fields
     **/
    static protected $fields = array(
        "id" => null,
        "topicId" => null,
        "uid" => null,
        "subject" => "",
        "post" => "",
        "postDate" => null,
        "editDate" => null,
        "lastPostDate" => null,
        "sticky" => 0,
        "visible" => 1,
    );

    /**
     * @brief primary
     **/
    static protected $primary = ["id"];

    /**
     * @brief voteTable
     **/
    static public $voteTable = "_discuss_thread_votes";

    /**
     * @brief pdo object for database access
     **/
    protected $pdo = null;
    // }}}

    // {{{ __construct()
    /**
     * @brief __construct
     *
     * @param mixed $
     * @return void
     **/
    public function __construct($pdo)
    {
        parent::__construct($pdo);

        $this->pdo = $pdo;
    }
    // }}}

    // {{{ loadByTopic()
    /**
     * @brief loadByTopic
     *
     * @param mixed $
     * @return void
     **/
    public static function loadByTopic($pdo, $topicId)
    {
        $fields = "thread." . implode(", thread.", self::getFields());
        $params = [
            "topicId" => $topicId,
        ];

        $query = $pdo->prepare(
            "SELECT
                $fields,
                IFNULL(SUM(vote.upvote), 0) AS upvotes,
                IFNULL(SUM(vote.downvote), 0) AS downvotes
            FROM
                {$pdo->prefix}_discuss_threads AS thread
                LEFT JOIN {$pdo->prefix}" . self::$voteTable . " AS vote
                ON thread.id = vote.id
            WHERE thread.topicId = :topicId
            GROUP BY thread.id
            ORDER BY thread.sticky DESC, thread.lastPostDate DESC"
        );
        $query->execute($params);

        // pass pdo-instance to constructor
        $query->setFetchMode(\PDO::FETCH_CLASS, get_called_class(), [$pdo]);
        $thread = $query->fetchAll();

        return $thread;

    }
    // }}}
    // {{{ loadById()
    /**
     * @brief loadById
     *
     * @param mixed $
     * @return void
     **/
    public static function loadById($pdo, $threadId)
    {
        $fields = "thread." . implode(", thread.", self::getFields());
        $params = [
            "threadId" => $threadId,
        ];

        $query = $pdo->prepare(
            "SELECT
                $fields,
                IFNULL(SUM(vote.upvote), 0) AS upvotes,
                IFNULL(SUM(vote.downvote), 0) AS downvotes
            FROM
                {$pdo->prefix}_discuss_threads AS thread
                LEFT JOIN {$pdo->prefix}" . self::$voteTable . " AS vote
                ON thread.id = vote.id
            WHERE thread.id = :threadId
            GROUP BY thread.id
            ORDER BY thread.sticky"
        );
        $query->execute($params);

        // pass pdo-instance to constructor
        $query->setFetchMode(\PDO::FETCH_CLASS, get_called_class(), array($pdo));
        $thread = $query->fetch();

        return $thread;

    }
    // }}}
    // {{{ loadByUser()
    /**
     * @brief loadByUser
     *
     * @param mixed $
     * @return void
     **/
    public static function loadByUser($pdo, $user, $range = null)
    {
        $fields = "thread." . implode(", thread.", self::getFields());
        $params = [
            "uid1" => $user->id,
            "uid2" => $user->id,
        ];
        $where = "";

        if (!is_null($range)) {
            $params["from"] = $range->getStartDate()->format("Y-m-d");
            $params["to"] = $range->getEndDate()->format("Y-m-d");
            $where = "AND thread.postDate >= :from AND thread.postDate < :to";
        }

        $query = $pdo->prepare(
            "SELECT $fields
            FROM
                {$pdo->prefix}_discuss_threads AS thread
                LEFT JOIN {$pdo->prefix}_discuss_posts AS post
                    ON thread.id = post.threadId
            WHERE
                (thread.uid = :uid1 OR post.uid = :uid2)
                AND thread.topicId IS NOT NULL
                $where
            GROUP BY thread.id
            ORDER BY thread.lastPostDate DESC"
        );
        $query->execute($params);

        // pass pdo-instance to constructor
        $query->setFetchMode(\PDO::FETCH_CLASS, get_called_class(), array($pdo));
        $threads = $query->fetchAll();

        return $threads;
    }
    // }}}

    // {{{ countByTopic()
    /**
     * @brief countByTopic
     *
     * @param mixed $
     * @return void
     **/
    public static function countByTopic($pdo, $topicId)
    {
        $params = [
            "topicId" => $topicId,
        ];

        $query = $pdo->prepare(
            "SELECT
                COUNT(*)
            FROM
                {$pdo->prefix}_discuss_threads AS thread
            WHERE thread.topicId = :topicId"
        );
        $query->execute($params);

        $count = $query->fetchColumn();

        return $count;

    }
    // }}}

    // {{{ loadPosts()
    /**
     * @brief loadPosts
     *
     * @param mixed $
     * @return void
     **/
    public function loadPosts($from, $to)
    {
        $posts = Post::loadByThread($this->pdo, $this->id, $from, $to);

        return $posts;
    }
    // }}}
    // {{{ filterWorkshopParticipantsToNotify()
    /**
     * @brief filterWorkshopParticipantsToNotify
     *
     * Filters workshop participants based on notification criteria.
     * Unlike filterUsersToNotify(), this method notifies ALL participants
     * regardless of whether they have unviewed posts.
     *
     * Criteria:
     * - 4-hour cooldown: skip if notified within last 4 hours
     * - NO check for unviewed posts (all participants are notified)
     *
     * @param array $users Array of user objects or user IDs to filter
     * @return array Array of user objects keyed by user ID
     **/
    public function filterEngagedUsersToNotify($users)
    {
        $usersToNotify = [];
        
        foreach ($users as $user) {
            $uid = is_object($user) ? $user->id : (int) $user;
            
            // Get user's view data for this thread
            $viewQuery = $this->pdo->prepare("
                SELECT viewDate, notificationDate 
                FROM {$this->pdo->prefix}_discuss_thread_views
                WHERE threadId = :threadId AND uid = :uid
            ");
            $viewQuery->execute([
                'threadId' => $this->id,
                'uid' => $uid,
            ]);
            $viewData = $viewQuery->fetch(\PDO::FETCH_ASSOC);
            
            // If user has no view record, they should be notified (first time)
            if (!$viewData) {
                $usersToNotify[$uid] = \Depage\Auth\CachedUser::loadById($this->pdo, $uid);
                continue;
            }
            
            // Check if user has viewed the thread AFTER their last notification
            // If yes, they're engaged and should be notified regardless of cooldown
            if ($viewData['notificationDate'] && $viewData['viewDate']) {
                $lastNotified = strtotime($viewData['notificationDate']);
                $lastViewed = strtotime($viewData['viewDate']);
                
                if ($lastViewed > $lastNotified) {
                    $usersToNotify[$uid] = \Depage\Auth\CachedUser::loadById($this->pdo, $uid);
                    continue;
                }
            }
            
            // User has NOT viewed since last notification
            // Apply 4-hour cooldown to prevent spam
            if ($viewData['notificationDate']) {
                $lastNotified = strtotime($viewData['notificationDate']);
                $fourHoursAgo = time() - (4 * 3600);
                
                if ($lastNotified > $fourHoursAgo) {
                    continue; // Notified recently and hasn't viewed, skip
                }
            }
            
            // Notify user (either no notification yet, or cooldown passed)
            $usersToNotify[$uid] = \Depage\Auth\CachedUser::loadById($this->pdo, $uid);
        }
        
        return $usersToNotify;
    }
    // }}}
    // {{{ filterUsersToNotify()
    /**
     * @brief filterUsersToNotify
     *
     * Filters a list of users based on notification criteria.
     * Returns only users who should be notified about new activity in this thread.
     *
     * Criteria:
     * - 4-hour cooldown: skip if notified within last 4 hours
     * - Unviewed posts: skip if user has viewed thread and has no unviewed posts
     *
     * @param array $users Array of user objects or user IDs to filter
     * @return array Array of user objects keyed by user ID
     **/
    public function filterUsersToNotify($users)
    {
        $usersToNotify = [];
        
        foreach ($users as $user) {
            $uid = is_object($user) ? $user->id : (int) $user;
            
            // Get user's view data for this thread
            $viewQuery = $this->pdo->prepare("
                SELECT viewDate, notificationDate 
                FROM {$this->pdo->prefix}_discuss_thread_views
                WHERE threadId = :threadId AND uid = :uid
            ");
            $viewQuery->execute([
                'threadId' => $this->id,
                'uid' => $uid,
            ]);
            $viewData = $viewQuery->fetch(\PDO::FETCH_ASSOC);
            
            // Check 4-hour cooldown
            if ($viewData && $viewData['notificationDate']) {
                $lastNotified = strtotime($viewData['notificationDate']);
                $fourHoursAgo = time() - (4 * 3600);
                if ($lastNotified > $fourHoursAgo) {
                    continue; // Notified recently, skip
                }
            }
            
            // Check if there are unviewed posts
            if ($viewData && $viewData['viewDate']) {
                $unviewedQuery = $this->pdo->prepare("
                    SELECT COUNT(*) as count
                    FROM {$this->pdo->prefix}_discuss_posts
                    WHERE threadId = :threadId
                    AND postDate > :viewDate
                ");
                $unviewedQuery->execute([
                    'threadId' => $this->id,
                    'viewDate' => $viewData['viewDate'],
                ]);
                $unviewedCount = $unviewedQuery->fetchColumn();
                
                // If no unviewed posts, skip
                if ($unviewedCount == 0) {
                    continue;
                }
            }
            // If user has no view record, they should be notified (first time)
            
            // User should be notified
            $usersToNotify[$uid] = \Depage\Auth\CachedUser::loadById($this->pdo, $uid);
        }
        
        return $usersToNotify;
    }
    // }}}
    // {{{ loadUsersToNotify()
    /**
     * @brief loadUsersToNotify
     *
     * Returns users who should be notified about new activity in this thread.
     * Includes:
     * - All participants (thread creator + posters) with unviewed posts
     * - Mentioned users (always notified, even if not participants)
     * 
     * Respects 4-hour cooldown per user.
     *
     * @param array $additionalUsers Array of user objects or IDs to add (e.g., mentioned users)
     * @return array Array of user objects keyed by user ID
     **/
    public function loadUsersToNotify($additionalUsers = [])
    {
        // 1. Get all participants (thread creator + all posters)
        $participantQuery = "
            SELECT DISTINCT uid FROM (
                SELECT thread.uid FROM {$this->pdo->prefix}_discuss_threads AS thread
                WHERE thread.id = :threadId1
                UNION
                SELECT post.uid FROM {$this->pdo->prefix}_discuss_posts AS post
                WHERE post.threadId = :threadId2
            ) AS participants
        ";
        
        $params = [
            "threadId1" => $this->id,
            "threadId2" => $this->id,
        ];
        
        $query = $this->pdo->prepare($participantQuery);
        $query->execute($params);
        
        $participantIds = $query->fetchAll(\PDO::FETCH_COLUMN);
        
        // 2. Convert participant IDs to user objects and add additional users
        $allUsers = [];
        foreach ($participantIds as $uid) {
            $allUsers[$uid] = \Depage\Auth\CachedUser::loadById($this->pdo, $uid);
        }
        
        if (!empty($additionalUsers)) {
            foreach ($additionalUsers as $u) {
                if (is_object($u)) {
                    $allUsers[$u->id] = $u;
                } else {
                    $allUsers[(int) $u] = \Depage\Auth\CachedUser::loadById($this->pdo, (int) $u);
                }
            }
        }
        
        // 3. Filter users based on notification criteria
        return $this->filterUsersToNotify($allUsers);
    }
    // }}}
    // {{{ addPost()
    /**
     * @brief addPost
     *
     * @param mixed
     * @return void
     **/
    public function addPost($text, $uid)
    {
        $post = new Post($this->pdo);
        $post->setData([
            'threadId' => $this->id,
            'post' => (string) $text,
            'uid' => $uid,
        ])
        ->save();

        return $post;
    }
    // }}}

    // {{{ getNumPosts()
    /**
     * @brief getNumPosts
     *
     * @param mixed
     * @return void
     **/
    public function getNumPosts()
    {
        return Post::countByThread($this->pdo, $this->id);
    }
    // }}}

    // {{{ setPost()
    /**
     * @brief setPost
     *
     * @param mixed $post
     * @return void
     **/
    public function setPost($post)
    {
        if (!empty($post) && substr($post, 0, 1) !== "<") {
            $post = "<p>" . str_replace("\n", "</p><p>", $post) . "</p>";
        }

        $this->data['post'] = $post;
        $this->dirty['post'] = true;

        return $this;
    }
    // }}}
    // {{{ setVisible()
    /**
     * @brief setVisible
     *
     * @param mixed $value
     * @return void
     **/
    protected function setVisible($value)
    {
        $this->data['visible'] = (int) $value;
        $this->dirty['visible'] = true;

        return $this;
    }
    // }}}

    // {{{ save()
    /**
     * save a notification object
     *
     * @public
     */
    public function save() {
        $fields = array();
        $primary = self::$primary[0];
        $isNew = $this->data[$primary] === null;

        if ($isNew) {
            $this->lastPostDate = date('Y-m-d H:i:s');
        }

        $dirty = array_keys($this->dirty, true);

        if (count($dirty) > 0) {
            if ($isNew) {
                $query = "INSERT INTO {$this->pdo->prefix}_discuss_threads";
            } else {
                $query = "UPDATE {$this->pdo->prefix}_discuss_threads";
            }
            foreach ($dirty as $key) {
                $fields[] = "$key=:$key";
            }
            $query .= " SET " . implode(",", $fields);

            if (!$isNew) {
                $query .= " WHERE $primary=:$primary";
                $dirty[] = $primary;
            }

            $params = array_intersect_key($this->data,  array_flip($dirty));

            $cmd = $this->pdo->prepare($query);
            $success = $cmd->execute($params);

            if ($isNew) {
                $this->data[$primary] = $this->pdo->lastInsertId();
            }

            if ($success) {
                $this->dirty = array_fill_keys(array_keys(static::$fields), false);
            }
        }
    }
    // }}}

    // {{{ processVote()
    /**
     * @brief processVote
     *
     * @return void
     **/
    public function processVote(\Depage\Auth\User $user)
    {
        if (!empty($user) && !empty($_POST['action']) && $_POST['action'] == "changeVote" && !empty($_POST['id']) && !empty($_POST['vote'])) {
            list($type, $id) = explode("-", $_POST['id']);

            if ($type == "post") {
                $el = Post::loadById($this->pdo, $id);
            } else if ($type == "thread" && $this->id == $id) {
                $el = $this;
            } else {
                return;
            }

            $el->vote($user->id, $_POST['vote']);

            $result = [
                'uid' => $user->id,
                'id' => "{$type}-{$el->id}",
                'upvotes' => $el->upvotes,
                'downvotes' => $el->downvotes,
            ];
            echo(json_encode($result, \JSON_NUMERIC_CHECK));
            die();
        }
    }
    // }}}
    // {{{ setLastViewedPost()
    /**
     * @brief setLastViewedPost
     *
     * @param mixed $
     * @return void
     **/
    public function setLastViewedPost($user, $post)
    {
        if (!$user) {
            return false;
        }
        if (!$post) {
            $postId = NULL;
        } else {
            $postId = $post->id;
        }

        $query = $this->pdo->prepare("
            INSERT INTO
                {$this->pdo->prefix}_discuss_thread_views
                (uid, threadId, postId, viewDate)
            VALUES
                (:uid, :threadId, :postId, NOW())
            ON DUPLICATE KEY UPDATE
                postId = VALUES(postId),
                viewDate = NOW()
        ");
        return $query->execute([
            'uid' => $user->id,
            'threadId' => $this->id,
            'postId' => $postId,
        ]);
    }
    // }}}
    // {{{ markUsersNotified()
    /**
     * @brief markUsersNotified
     *
     * Updates the notificationDate for specified users in this thread.
     * This prevents users from receiving duplicate notifications within 4 hours.
     *
     * @param array $users Array of user objects or user IDs to mark as notified
     * @return void
     **/
    public function markUsersNotified($users)
    {
        if (empty($users)) {
            return;
        }
        
        $uids = [];
        foreach ($users as $user) {
            if (is_object($user)) {
                $uids[] = $user->id;
            } else {
                $uids[] = (int) $user;
            }
        }
        
        if (empty($uids)) {
            return;
        }
        
        $placeholders = implode(',', array_fill(0, count($uids), '?'));
        
        $query = $this->pdo->prepare("
            UPDATE {$this->pdo->prefix}_discuss_thread_views
            SET notificationDate = NOW()
            WHERE threadId = ?
            AND uid IN ($placeholders)
        ");
        
        $params = array_merge([$this->id], $uids);
        $query->execute($params);
    }
    // }}}
    // {{{ getLastViewedPost()
    /**
     * @brief getLastViewedPost
     *
     * @param mixed $user
     * @return void
     **/
    public function getLastViewedPost($user)
    {
        if (!$user) {
            return false;
        }

        return Post::loadByUserLastViewed($this->pdo, $this, $user);
    }
    // }}}
}

// vim:set ft=php sw=4 sts=4 fdm=marker et :
