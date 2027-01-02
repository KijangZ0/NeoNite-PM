<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____  
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \ 
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/ 
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_| 
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 * 
 *
*/

namespace pocketmine\entity;

use pocketmine\entity\goals\BodyControl;
use pocketmine\entity\goals\GoalSelector;
use pocketmine\entity\goals\JumpControl;
use pocketmine\entity\goals\LookControl;
use pocketmine\entity\goals\MoveControl;
use pocketmine\entity\goals\PathNavigation;
use pocketmine\entity\goals\Sensing;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\level\Level;
use pocketmine\math\Vector3;
use pocketmine\network\protocol\AnimatePacket;
use pocketmine\network\ProtocolInfo as NetworkProtocolInfo;
use pocketmine\Player;
use pocketmine\Server;

abstract class Creature extends Living{
	public $attackingTick = 0;

	/*
	 * =========================================================================
	 * MCPE 0.14.3 goal-based mob AI (entity/goals folder)
	 * =========================================================================
	 *
	 * Reconstructed pipeline (libminecraftpe.so, Ghidra):
	 *   Mob::_ctor                       addr 0x004ec044
	 *     - LookControl   (Mob+0xc48)
	 *     - MoveControl   (Mob+0xc4c)
	 *     - JumpControl   (Mob+0xc50)
	 *     - BodyControl   (Mob+0xc54)
	 *     - PathNavigation(Mob+0xc58, follow range 16.0)
	 *     - Sensing       (Mob+0xc5c)
	 *     - GoalSelector  (Mob+0xc60) goals
	 *     - GoalSelector  (Mob+0xc6c) target goals
	 *   Mob::newServerAiStep            addr 0x004d5324
	 *     1. numServerAiSteps++
	 *     2. checkDespawn()
	 *     3. Sensing cache wipe
	 *     4. targetGoalSelector->tick()
	 *     5. goalSelector->tick()
	 *     6. navigation->tick()
	 *     7. aiStep()
	 *     8. moveControl->tick(), lookControl->tick(), jumpControl->tick()
	 *   Mob::checkDespawn                addr 0x004ce7b0 / 0x004ceb08
	 *
	 * Toggled by genisys.yml -> mobs.ai (default true). When disabled the
	 * legacy standing-still behaviour from before is kept.
	 */

	/** @var GoalSelector|null */
	public $goalSelector = null;
	/** @var GoalSelector|null */
	public $targetGoalSelector = null;
	/** @var PathNavigation|null */
	public $navigation = null;
	/** @var LookControl|null */
	public $lookControl = null;
	/** @var MoveControl|null */
	public $moveControl = null;
	/** @var JumpControl|null */
	private $jumpControl = null;
	/** @var BodyControl|null */
	private $bodyControl = null;
	/** @var Sensing|null */
	public $sensing = null;

	/** @var Creature|Player|null current attack target (PathfinderMob+0xcd8) */
	protected $attackTarget = null;
	/** @var Creature|null PathfinderMob::mLastHurtByMob */
	protected $lastHurtByMob = null;
	/** @var Creature|null PathfinderMob::mLastHurtMob */
	protected $lastHurtMob = null;
	/** @var int PathfinderMob::mNoActionTime */
	protected $noActionTime = 0;
	/** @var bool persistent flag - persistent mobs never despawn (Mob+0xcc5 inverted) */
	protected $persistent = false;
	/** @var bool Mob+0x131-ish jumping flag from JumpControl */
	protected $aiJumping = false;
	/** @var float AI walk speed in blocks/tick, set by MoveControl (setAIMoveSpeed) */
	protected $aiMoveSpeed = 0.0;
	/** @var float base movement speed attribute (SharedAttributes::MOVEMENT_SPEED) */
	protected $movementSpeed = 0.25;
	/** @var Vector3|null restriction center (PathfinderMob+0xcec) */
	/**
	 * Head rotation, driven by LookControl while $yaw stays the body
	 * rotation driven by MoveControl (the binary keeps them apart; the
	 * walk direction follows the BODY yaw, the model looks with the head).
	 *
	 * @var float
	 */
	public $headYaw = 0.0;

	/**
	 * AI mobs sync their position every tick: they walk only ~0.06
	 * blocks per tick and the historical 0.2-block gate would leave
	 * the 0.14-0.16 clients extrapolating (and dipping under their own
	 * gravity) for two ticks out of three - the visible y jitter.
	 *
	 * @var float
	 */
	protected $movementPacketThreshold = 0.0001;

	/**
	 * Mobs never broadcast SetEntityMotion: the 0.14-0.16 clients
	 * simulate received motion locally (their own friction + gravity)
	 * and fight the server's per-tick absolute positions - the walking
	 * y jitter. Pure position sync like the vanilla/PureEntities
	 * servers; knockback still shows through the per-tick MoveEntity
	 * packets. See Entity::$broadcastMotion.
	 */
	protected $broadcastMotion = false;

	/**
	 * Sends the body and head rotations separately.
	 */
	public function addMovement($x, $y, $z, $yaw, $pitch, $headYaw = null, $eyeHeight = 0.0){
		if($this->chunk !== null){
			$this->level->addEntityMovement($this->chunk->getX(), $this->chunk->getZ(), $this->id, $x, $y, $z, $yaw, $pitch, $headYaw === null ? $this->headYaw : $headYaw, $eyeHeight);
		}
	}

		/**
	 * Mob +0x1ad (Zombie::setBaby / Skeleton::finalizeMobSpawn set it):
	 * true for monsters that burn in daylight - adult zombies and normal
	 * skeletons; baby zombies and wither skeletons are exempt.
	 *
	 * @var bool
	 */
	protected $sunburns = false;

	public function setSunburns($sunburns = true){
		$this->sunburns = (bool) $sunburns;
	}

	public function doesSunburn(){
		return $this->sunburns;
	}

	/**
	 * Wall climber flag (WallClimberPathNavigation mobs - Spider,
	 * CaveSpider): while pressing forward against a wall the mob
	 * climbs it instead of grinding against it, vanilla ladder
	 * physics (motionY 0.2, no fall damage).
	 *
	 * @var bool
	 */
	protected $climbsWalls = false;

	/**
	 * Swell direction (Creeper synched data 0x10): -1 idle, 1 swelling.
	 * The SwellGoal drives it; mob subclasses tick the fuse from it.
	 *
	 * @var int
	 */
	protected $swellDir = -1;

	/**
	 * @return bool
	 */
	public function canWallClimb(){
		return $this->climbsWalls;
	}

	/**
	 * Creeper::setSwellDir(int) - synched data 0x10 (DATA_SWELL_DIRECTION).
	 *
	 * @param int $dir
	 */
	public function setSwellDir($dir){
		$this->swellDir = (int) $dir;
	}

	/**
	 * Creeper::getSwellDir()
	 *
	 * @return int
	 */
	public function getSwellDir(){
		return $this->swellDir;
	}

	/**
	 * Per-tick swell hook (Creeper fuse). The base creature has no
	 * swell state; overridden by Creeper.
	 */
	protected function swellTick(){
	}

	/**
	 * True while this mob is actively climbing a wall: a wall climber
	 * that is pressing forward (navigation alive) against a wall it
	 * collided with horizontally.
	 *
	 * @return bool
	 */
	protected function isClimbing(){
		return $this->climbsWalls
			and $this->isCollidedHorizontally
			and $this->navigation !== null
			and !$this->navigation->isDone()
			and !$this->isInsideOfWater();
	}

	/**
	 * PathfinderMob::setNoActionTime. mNoActionTime normally counts up
	 * in checkDespawn while no player is within 32 blocks and gates the
	 * wander goals off after 100 ticks (vanilla). A setter lets plugins
	 * keep headless mobs active.
	 *
	 * @param int $time
	 */
	public function setNoActionTime($time){
		$this->noActionTime = (int) $time;
	}

protected $restrictCenter = null;
	/** @var float restriction radius (PathfinderMob+0xce8), -1 when none */
	protected $restrictRadius = -1.0;
	/** @var bool PathfinderMob::mTempted */
	public $tempted = false;
	/** @var bool breeding flag (AgableMob::mInLove) */
	protected $inLove = false;
	/** @var int love cooldown after breeding */
	protected $loveCooldown = 0;
	/** @var int number of completed AI steps (Mob+0x2fe numServerAiSteps) */
	public $numServerAiSteps = 0;
	/** @var int swing animation tick counter */
	protected $swingTicks = -1;
	/** @var int swing duration guard */
	protected $swingDuration = -1;
	/** @var int seconds the mob is already "in love" for BreedGoal */
	public $inLoveTicks = 0;
	/** @var int growing age for babies (AgableMob::mAge; <0 = baby, counts up) */
	public $growingAge = 0;
	/** @var int forced age timer */
	public $forcedAgeTimer = 0;
	/** @var \pocketmine\utils\Random|null per-mob Random (Mob+0x6f MT19937) */
	public $aiRandom = null;

	/**
	 * Whether the MCPE 0.14.3 goal AI runs for this mob.
	 *
	 * @return bool
	 */
	public function isMobAiEnabled(){
		return $this->server->mobsAIEnabled;
	}

	/**
	 * Override in mob classes to register their MCPE 0.14.3 goal sets
	 * (same goals and priorities as the decompiled constructors).
	 *
	 * @param GoalSelector $goals
	 * @param GoalSelector $targets
	 */
	protected function registerGoals(GoalSelector $goals, GoalSelector $targets){
	}

	protected function initAI(){
		$this->headYaw = $this->yaw;
		if($this->goalSelector !== null){
			return;
		}
		$this->aiRandom = new \pocketmine\utils\Random();
		$this->goalSelector = new GoalSelector();
		$this->targetGoalSelector = new GoalSelector();
		$this->navigation = new PathNavigation($this, $this->getFollowRange());
		$this->lookControl = new LookControl($this);
		$this->moveControl = new MoveControl($this);
		$this->jumpControl = new JumpControl($this);
		$this->bodyControl = new BodyControl($this);
		$this->sensing = new Sensing($this);
		$this->registerGoals($this->goalSelector, $this->targetGoalSelector);
	}

	/**
	 * Mob::newServerAiStep - the goal AI tick pipeline.
	 */
	public function serverAiStep(){
		$this->numServerAiSteps++;
		$this->checkDespawn();

		$this->sensing->clear();

		$this->targetGoalSelector->tick();
		$this->goalSelector->tick();

		$this->navigation->tick();
		$this->aiStep();

		$this->moveControl->tick();
		$this->lookControl->tick();
		$this->jumpControl->tick();
		$this->bodyControl->tick();

		// swing animation counter (Mob::updateAttackAnim)
		if($this->swingTicks >= 0){
			$this->swingTicks++;
			if($this->swingTicks >= $this->getCurrentSwingDuration()){
				$this->swingTicks = -1;
				$this->swingDuration = -1;
				$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_ACTION, false);
			}
		}
	}

	/**
	 * Mob::aiStep (addr 0x004ca168) - converts the AI state (jumping
	 * flag, aiMoveSpeed from MoveControl, wanted direction) into the
	 * motion that the engine's physics step consumes.
	 */
	public function aiStep(){
		if(!$this->isAlive() or $this->isInsideOfSolid()){
			return;
		}

		/*
		 * Mob::aiStep sunburn block (0.14.3): zombies and skeletons that
		 * are in daylight (day time, bright enough, clear sky above) and
		 * not in water catch fire for 8 seconds, every second tick.
		 */
		if($this->sunburns and !$this->isInsideOfWater() and (($this->server->getTick() & 1) === 0)){
			$level = $this->getLevel();
			if(($level->getTime() % 24000) < 12000 and !$this->hasEffect(Effect::FIRE_RESISTANCE)){
				$x = (int) floor($this->x);
				$y = (int) floor($this->y);
				$z = (int) floor($this->z);
				$darken = MobFactory::getSkyDarken($level);
				$effective = max($level->getBlockLightAt($x, $y, $z), $level->getBlockSkyLightAt($x, $y, $z) - $darken);
				// decompiled: brightness(1.0) - skyDarken/15 > 0.5
				if($effective - $darken > 7.5 and $this->canSeeSky($level, $x, $y, $z)){
					$this->setOnFire(8);
				}
			}
		}

		// reset the walk speed each step like aiStep does, MoveControl
		// overwrites it again when it has a wanted position
		$this->aiMoveSpeed = $this->movementSpeed;

		$this->moveControlApply();

		if($this->aiJumping and $this->onGround){
			$this->jumpFromGround();
		}

		// legacy knockback-style friction is handled by the physics step
	}

	/**
	 * Turns the move control's wanted position into motion, with the
	 * auto-step rule from the engine's Y-axis walker (Creature::ifjump):
	 * when the block column ahead is a climbable step, jump.
	 */
	/**
	 * Sky visibility for the sunburn rule. The chunk heightmap is NOT
	 * maintained by Level::setBlock in this engine, so player-built
	 * cover would not be seen through getHighestBlockAt() - scan the
	 * column instead. Transparent blocks (glass) let sunlight through.
	 *
	 * @param Level $level
	 * @param int   $x
	 * @param int   $y feet block y
	 * @param int   $z
	 *
	 * @return bool
	 */
	public function canSeeSky(Level $level, $x, $y, $z){
		for($sy = $y + 1; $sy <= 127; $sy++){
			$id = $level->getBlockIdAt($x, $sy, $z);
			if($id !== 0 and !\pocketmine\block\Block::get($id)->isTransparent()){
				return false;
			}
		}
		return true;
	}

	/**
	 * Entity::isInWaterOrRain (addr 0x004a03b4): the engine's "wet"
	 * check - swimming, or standing somewhere the rain can reach (the
	 * Weather::isRainingAt path, i.e. raining AND the sky visible from
	 * the entity's position). Drives the wolf's wet tint/shake, the
	 * blaze's rain damage and the enderman's rain panic.
	 *
	 * @return bool
	 */
	public function isInWaterOrRain(){
		if($this->isInsideOfWater()){
			return true;
		}

		$weather = $this->level->getWeather();
		if($weather === null or $weather->isSunny() or $weather->isThunder()){
			//no rain falling at all (thunder-without-rain does not wet)
			return false;
		}

		/*
		 * Weather::isRainingAt also checks the sky coverage: rain does
		 * not reach entities under a roof, so the column scan from the
		 * sunburn rule is reused.
		 */
		return $this->canSeeSky($this->level, (int) floor($this->x), (int) floor($this->y), (int) floor($this->z));
	}

		protected function moveControlApply(){
		$control = $this->moveControl;
		if($control === null or !$control->hasWanted()){
			return;
		}

		$dx = $control->getWantedX() - $this->x;
		$dz = $control->getWantedZ() - $this->z;
		$dist = sqrt($dx * $dx + $dz * $dz);

		if($dist < 0.05){
			return;
		}

		/*
		 * Mob::travel (0.14.3): the walk input is FORWARD along the mob's
		 * facing - MoveControl::tick has already turned $this->yaw toward
		 * the wanted position (max 30 deg/tick) and set aiMoveSpeed. The
		 * mob therefore arcs toward its target instead of beelining:
		 * moving along the direct target vector made mobs strafe and walk
		 * backwards while their model was still turning.
		 */
		$rad = deg2rad($this->yaw);
		/*
		 * Vanilla ground travel: the walk input is
		 * speedAttribute * 0.1 * blockFriction(0.6)/... which lands at
		 * roughly attribute * 0.35 blocks/tick (zombie 0.23 -> ~0.08
		 * blocks/tick, ~1.6 blocks/s). The old 0.7 factor was about
		 * double vanilla - "mobs walk slightly faster than normal".
		 *
		 * The speed is the BASE attribute times the goal's wanted-speed
		 * multiplier (PathNavigation::moveTo's $speed, e.g. PanicGoal's
		 * 2.6x): aiStep resets $this->aiMoveSpeed BEFORE this runs and
		 * MoveControl::tick re-applies it only afterwards, so reading
		 * aiMoveSpeed here permanently erased every multiplier - panicking
		 * animals, fleeing creepers and leaping wolves all walked at the
		 * plain base speed ("hit a cow and it just keeps walking").
		 */
		$speed = $this->movementSpeed * $control->getSpeed() * 0.35; // blocks/tick
		$this->aiMoveSpeed = $this->movementSpeed * $control->getSpeed();
		$this->motionX = -sin($rad) * $speed;
		$this->motionZ = cos($rad) * $speed;

		/*
		 * Auto-step jump, tested in the FACING direction (Mob travel
		 * checks the block in front of the mob, not the one under the
		 * target). 0.5 ahead keeps the takeoff close to the step face:
		 * a full 0.42 jump only stays above a 1 block step for ~6
		 * ticks (~0.96 blocks of forward travel), so jumping from
		 * farther out wastes the arc bumping into the step face.
		 */
		if($this->onGround and !$this->isInsideOfWater() and $this->level->isChunkLoaded((int) floor($this->x) >> 4, (int) floor($this->z) >> 4)){
			$fx = (int) floor($this->x - sin($rad) * 0.5);
			$fz = (int) floor($this->z + cos($rad) * 0.5);
			$targetY = $this->ifjump($this->level, new Vector3($fx, (int) floor($this->y), $fz), true);
			if($targetY !== false and $targetY > $this->y + 0.3){
				$this->jumpFromGround();
			}
		}
	}

	/**
	 * Mob::jumpFromGround (addr 0x004cd93c) - 0.42 block/tick jump.
	 */
	public function jumpFromGround(){
		if($this->isInsideOfWater()){
			$this->motionY += 0.04;
		}else{
			$this->motionY = 0.42;
			if($this->isSprinting()){
				$f = 0.2 * sqrt($this->motionX * $this->motionX + $this->motionZ * $this->motionZ);
				$this->motionX -= $this->motionX / $f * 0.2;
				$this->motionZ -= $this->motionZ / $f * 0.2;
			}
		}
	}

	/**
	 * Mob::checkDespawn (addr 0x004ce7b0 / 0x004ceb08) - also updates
	 * PathfinderMob::mNoActionTime (nearest-player within 32 blocks).
	 */
	public function checkDespawn(){
		$nearest = null;
		$bestDistSq = PHP_INT_MAX;

		foreach($this->level->getPlayers() as $player){
			if(!$player->isOnline() or $player->isSpectator()){
				continue;
			}
			$distSq = ($player->x - $this->x) ** 2 + ($player->y - $this->y) ** 2 + ($player->z - $this->z) ** 2;
			if($distSq < $bestDistSq){
				$bestDistSq = $distSq;
				$nearest = $player;
			}
		}

		if($nearest === null){
			$this->noActionTime++;
			return;
		}

		// Level::getNearestPlayer(..., 32) equivalent for noActionTime
		if($bestDistSq > 1024.0){
			$this->noActionTime++;
		}else{
			$this->noActionTime = 0;
		}

		if($bestDistSq > 9216.0){ // 96 blocks
			if(!$this->persistent and $this->numServerAiSteps > 600 and mt_rand(0, 799) === 0){
				$this->close();
			}
			return;
		}

		// within 96 blocks: idle mobs still despawn eventually (32+ radius)
		if($this->numServerAiSteps > 600 and mt_rand(0, 799) === 0 and $bestDistSq > 1024.0 and !$this->persistent and $this->removeWhenFarAway()){
			$this->close();
		}
	}

	/**
	 * Mob::_removeWhenFarAway (addr 0x0049e020) - inverted persistence.
	 *
	 * @return bool
	 */
	public function removeWhenFarAway(){
		return !$this->persistent;
	}

	/**
	 * Mob::setPersistent (addr 0x004ec2b0-ish)
	 */
	public function setPersistent(){
		$this->persistent = true;
	}

	/**
	 * @return bool
	 */
	public function isPersistent(){
		return $this->persistent;
	}

	/**
	 * Mob::setJumping (addr 0x004c5ee0-ish, called by JumpControl::tick)
	 *
	 * @param bool $jumping
	 */
	public function setJumping($jumping){
		$this->aiJumping = (bool) $jumping;
	}

	/**
	 * @return bool
	 */
	public function isJumping(){
		return $this->aiJumping;
	}

	/**
	 * Mob::setAIMoveSpeed (virtual +0x228)
	 *
	 * @param float $speed
	 */
	public function setAiMoveSpeed($speed){
		$this->aiMoveSpeed = (float) $speed;
	}

	/**
	 * SharedAttributes::MOVEMENT_SPEED current value.
	 *
	 * @return float
	 */
	public function getMovementSpeed(){
		return $this->movementSpeed;
	}

	/**
	 * SharedAttributes::FOLLOW_RANGE - 35.0 for zombies (0.14.3
	 * Zombie::registerAttributes), shared by most mobs. Used as the
	 * pathfinding/chase clamp.
	 *
	 * @return float
	 */
	public function getFollowRange(){
		return 35.0;
	}

	/**
	 * @param float $speed
	 */
	public function setMovementSpeed($speed){
		$this->movementSpeed = (float) $speed;
	}

	/**
	 * Mob::swing (addr 0x004cfdf0) - attack arm swing animation.
	 * 0.14 has no dedicated entity event for mob swings, so the
	 * generic DATA_FLAG_ACTION bit is pulsed.
	 */
	public function swing(){
		if($this->swingTicks >= 0 and $this->swingTicks < $this->getCurrentSwingDuration()){
			return;
		}
		$this->swingTicks = 0;
		$this->swingDuration = $this->getCurrentSwingDuration();
		$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_ACTION, true);

		/*
		 * The client-side swing: AnimatePacket action 1, the same
		 * packet the server echoes for player swings. The
		 * DATA_FLAG_ACTION metadata bit alone renders nothing for
		 * mobs on 1.0+ clients, so the packet stays there.
		 *
		 * Vanilla 0.14-0.16 servers NEVER sent action 1 for a mob:
		 * the 0.14.3 client gates it behind EntityClassTree::isPlayer
		 * (LegacyClientNetworkHandler::handle(AnimatePacket*)) and
		 * simply ignores it, and 0.16 is the build users report
		 * crashing at the moment a mob melee lands. Only viewers on
		 * protocols that actually use server-driven swings (1.0+)
		 * receive it.
		 */
		$pk = new AnimatePacket();
		$pk->eid = $this->getId();
		$pk->action = 1;
		foreach($this->hasSpawned as $player){
			if($player->getProtocol()->has(NetworkProtocolInfo::CAP_SERVER_SWING)){
				$player->dataPacket($pk);
			}
		}
	}

	/**
	 * Holds the item-use / bow-draw pose up (DATA_FLAG_ACTION). Used
	 * by the ranged goals while winding up a shot. Must not be called
	 * while the swing counter runs - it clears the flag on expiry.
	 *
	 * @param bool $aiming
	 */
	public function setAiming($aiming){
		$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_ACTION, (bool) $aiming);
	}

	/**
	 * @return int
	 */
	public function getCurrentSwingDuration(){
		return 6;
	}

	/**
	 * @return bool
	 */
	public function isSwinging(){
		return $this->swingTicks >= 0;
	}

	/**
	 * @return PathNavigation
	 */
	public function getNavigation(){
		return $this->navigation;
	}

	/**
	 * @return LookControl
	 */
	public function getLookControl(){
		return $this->lookControl;
	}

	/**
	 * @return MoveControl
	 */
	public function getMoveControl(){
		return $this->moveControl;
	}

	/**
	 * @return JumpControl
	 */
	public function getJumpControl(){
		return $this->jumpControl;
	}

	/**
	 * @return Sensing
	 */
	public function getSensing(){
		return $this->sensing;
	}

	/**
	 * PathfinderMob::getAttackTarget (virtual +0x2a8)
	 *
	 * @return Creature|Player|null
	 */
	public function getTarget(){
		// a closed/despawned target is no target at all - goals must
		// never dereference a ghost (a quit player stays referenced
		// here otherwise, and mobs keep chasing its frozen position)
		if($this->attackTarget !== null and ($this->attackTarget->closed or !$this->attackTarget->isAlive())){
			return null;
		}
		return $this->attackTarget;
	}

	/**
	 * PathfinderMob::setAttackTarget (virtual +0x2ac)
	 *
	 * @param Creature|Player|null $target
	 */
	public function setTarget($target){
		$this->attackTarget = ($target instanceof Entity and $target->isAlive()) ? $target : null;
		if($target === null){
			$this->navigation->stop();
		}
	}

	/**
	 * @return Creature|null
	 */
	public function getLastHurtByMob(){
		if($this->lastHurtByMob !== null and ($this->lastHurtByMob->closed or !$this->lastHurtByMob->isAlive())){
			return null;
		}
		return $this->lastHurtByMob;
	}

	/**
	 * @param Creature|null $mob
	 */
	public function setLastHurtByMob($mob){
		if($mob !== null and $mob !== $this){
			$this->lastHurtByMob = $mob;
		}
	}

	/**
	 * @return Creature|null
	 */
	public function getLastHurtMob(){
		return $this->lastHurtMob;
	}

	/**
	 * @param Creature|null $mob
	 */
	public function setLastHurtMob($mob){
		$this->lastHurtMob = $mob;
	}

	/**
	 * PathfinderMob::getNoActionTime (addr 0x004e405c-ish)
	 *
	 * @return int
	 */
	public function getNoActionTime(){
		return $this->noActionTime;
	}

	/**
	 * PathfinderMob::restrictTo (addr 0x004d8488-ish)
	 *
	 * @param Vector3 $pos
	 * @param float   $radius
	 */
	public function restrictTo(Vector3 $pos, $radius){
		$this->restrictCenter = new Vector3($pos->x, $pos->y, $pos->z);
		$this->restrictRadius = (float) $radius;
	}

	/**
	 * PathfinderMob::clearRestriction (addr 0x004cf784-ish)
	 */
	public function clearRestriction(){
		$this->restrictRadius = -1.0;
	}

	/**
	 * @return bool
	 */
	public function hasRestriction(){
		return $this->restrictRadius !== -1.0;
	}

	/**
	 * @return Vector3
	 */
	public function getRestrictCenter(){
		return $this->restrictCenter !== null ? $this->restrictCenter : new Vector3($this->x, $this->y, $this->z);
	}

	/**
	 * @return float
	 */
	public function getRestrictRadius(){
		return $this->restrictRadius;
	}

	/**
	 * PathfinderMob::isWithinRestriction(BlockPos const&) (addr 0x004d13b4)
	 *
	 * @param Vector3 $pos
	 *
	 * @return bool
	 */
	public function isWithinRestriction(Vector3 $pos){
		if(!$this->hasRestriction()){
			return true;
		}
		$c = $this->restrictCenter;
		$dx = $c->x - $pos->x;
		$dy = $c->y - $pos->y;
		$dz = $c->z - $pos->z;
		return ($dx * $dx + $dy * $dy + $dz * $dz) < $this->restrictRadius * $this->restrictRadius;
	}

	/**
	 * PathfinderMob::setTempted / getTempted (addr 0x004a5b7c / 0x004d537c)
	 * - a SynchedEntityData flag, so it rides DATA_FLAGS bit 6.
	 *
	 * @param bool $tempted
	 */
	public function setTempted($tempted){
		$this->tempted = (bool) $tempted;
		$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_TEMPTED, (bool) $tempted, self::DATA_TYPE_LONG);
	}

	/**
	 * @return bool
	 */
	public function isTempted(){
		return $this->tempted;
	}

	/**
	 * PathfinderMob::_getWalkTargetValue (addr 0x0049e144) - base: 0.
	 * Monster override (addr 0x00528728): 0.5 - brightness.
	 *
	 * @param int $x
	 * @param int $y
	 * @param int $z
	 *
	 * @return float
	 */
	public function getWalkTargetValue($x, $y, $z){
		return 0.0;
	}

	/**
	 * PathfinderMob::canAttack - difficulty and aliveness gating.
	 *
	 * @param Entity $target
	 * @param bool   $checkInvulnerable
	 *
	 * @return bool
	 */
	public function canAttack(Entity $target, $checkInvulnerable = true){
		if($target === $this or !$target->isAlive()){
			return false;
		}
		if($target instanceof Player){
			if($target->isCreative() or $target->isSpectator()){
				return false;
			}
		}
		return true;
	}

	/**
	 * Mob::doHurtTarget hook - melee damage from a mob, with the 0.14.3
	 * knockback (Mob::knockback addr 0x004c7d0c).
	 *
	 * @param Entity $target
	 * @param int    $damage
	 *
	 * @return bool
	 */
	public function doHurtTarget(Entity $target, $damage = 2){
		if(!$target->isAlive()){
			return false;
		}
		$ev = new EntityDamageByEntityEvent($this, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $damage);
		$target->attack($ev->getFinalDamage(), $ev);
		return !$ev->isCancelled();
	}

	/**
	 * @return bool
	 */
	public function isInLove(){
		return $this->inLove and $this->loveCooldown <= 0;
	}

	public function setInLove($love = true){
		$this->inLove = (bool) $love;
		$this->inLoveTicks = 0;
		if($love){
			$this->loveCooldown = 0;
		}

		/*
		 * AgableMob::setInLove syncs the synched-data IN_LOVE bit - the
		 * client-side hearts while the animal looks for a mate. The bit
		 * lives in the DATA_FLAGS long (7 on every wire generation, below
		 * the 1.1 shift range), and writeMetadata16 forwards it since the
		 * state-bit mask was widened.
		 */
		$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_INLOVE, (bool) $love, self::DATA_TYPE_LONG);
	}

	/**
	 * AgableMob::getAge() - < 0 while a baby.
	 *
	 * @return int
	 */
	public function getAge(){
		return $this->growingAge;
	}

	/**
	 * AgableMob::setAge(int)
	 *
	 * @param int $age
	 */
	public function setAge($age){
		$this->growingAge = (int) $age;

		/*
		 * Keep the synched baby bit in step with the age: a negative
		 * age IS a baby client-side (Ageable DATA_AGEABLE_FLAGS key), so
		 * every entry point (breeding, NBT load, plugins) stays
		 * consistent without each caller re-setting the flag. The key
		 * is an Ageable concept - monsters have no such key.
		 */
		if($this instanceof Ageable){
			$this->setDataFlag(Ageable::DATA_AGEABLE_FLAGS, Ageable::DATA_FLAG_BABY, $age < 0);
		}
	}

	public function onUpdate($tick){
		if(!$this instanceof Human){
			if($this->attackingTick > 0){
				$this->attackingTick--;
			}

			/*
			 * Mobs keep THEMSELVES in the tick queue while the AI runs.
			 * The chunk-tick lottery re-schedules entities only when
			 * their chunk is picked (per-tick: 16, radius: 3 by default -
			 * roughly a third of the chunks each tick), so relying on it
			 * made mobs tick - and move - at a fraction of their real
			 * speed. Dead mobs fall back to Entity::onUpdate's own
			 * despawn/close handling.
			 */
			$aiOn = $this->isAlive() and $this->isMobAiEnabled() and $this->level !== null;
			if($aiOn){
				$this->scheduleUpdate();
			}

			if($this->isAlive()){
				/*
				 * Never run the AI or physics inside an unloaded chunk:
				 * Level::getBlock() answers AIR for those, so gravity
				 * would pull the mob through the floor into the void
				 * (collision cubes come back empty). The mob waits
				 * frozen until the chunk loads again.
				 */
				if(!$this->level->isChunkLoaded((int) floor($this->x) >> 4, (int) floor($this->z) >> 4)){
					return parent::onUpdate($tick);
				}

				if($aiOn and $this->goalSelector === null){
					$this->initAI();
				}

				if($aiOn){
					$this->serverAiStep();
				}

				/*
				 * AgableMob::entityAgeTick + the love timer from
				 * Mob::livingTick: negative age (baby) counts up to 0 and
				 * clears the synched baby flag on growing up, positive age
				 * is the post-breed cooldown counting down, and being in
				 * love times out after 600 ticks (30s) without a partner.
				 * Without this, babies stayed babies forever and a fed
				 * animal loved forever. Every Ageable gets it - animals,
				 * baby villagers, squids.
				 */
				if($this instanceof Ageable){
					if($this->growingAge < 0){
						$this->growingAge++;
						if($this->growingAge === 0){
							$this->setDataFlag(Ageable::DATA_AGEABLE_FLAGS, Ageable::DATA_FLAG_BABY, false);
						}
					}elseif($this->growingAge > 0){
						$this->growingAge--;
					}

					if($this->inLove){
						$this->inLoveTicks++;
						if($this->inLoveTicks > 600){
							$this->setInLove(false);
						}
					}
				}

				if($this->loveCooldown > 0){
					$this->loveCooldown--;
				}

				/*
				 * Vanilla applies gravity AFTER the move (motionY is
				 * consumed by the movement first, then decays). The old
				 * order (gravity first) made a 0.42 jump decay to a
				 * 0.90 block apex - short of a 1 block step, so every
				 * mob hopped in place against ledges forever. Vanilla
				 * order: first tick rises the full 0.42, apex 1.25.
				 *
				 * Wall climbers (spiders) do not fall while they are
				 * holding forward against a wall: they climb it at the
				 * vanilla ladder ceiling (0.2 blocks/tick) and reset
				 * flag (isCollidedHorizontally) of the PREVIOUS move,
				 * one tick lag is fine.
				 */
				if($this->isClimbing()){
					$this->fallDistance = 0;
					$this->motionY = 0.2;
				}

				$this->move($this->motionX, $this->motionY, $this->motionZ);

				$friction = 1 - $this->drag;

				if($this->onGround and (abs($this->motionX) > 0.00001 or abs($this->motionZ) > 0.00001)){
					$friction = $this->getLevel()->getBlock($this->temporalVector->setComponents((int) floor($this->x), (int) floor($this->y - 1), (int) floor($this->z) - 1))->getFrictionFactor() * $friction;
				}

				$this->motionX *= $friction;
				$this->motionZ *= $friction;

				if($this->onGround){
					// move() zeroed the collided motionY; vanilla order
					// bounces before gravity is applied
					$this->motionY *= -0.5;
				}

				$this->motionY = ($this->motionY - $this->gravity) * (1 - $this->drag);

				$this->updateMovement();

				$this->swellTick();
			}
		}

		/*
		 * Entity::onUpdate runs entityBaseTick (fire ticks, effects, air,
		 * despawn/close handling) - it must always run. The AI mobs simply
		 * stay in the tick queue (scheduleUpdate above) instead of relying
		 * on its "has update" answer.
		 */
		$update = parent::onUpdate($tick);

		return $aiOn ? true : $update;
	}

	public function willMove($distance = 36){
		foreach($this->getViewers() as $viewer){
			if($this->distance($viewer->getLocation()) <= $distance) return true;
		}
		return false;
	}

	public function attack($damage, EntityDamageEvent $source){
		parent::attack($damage, $source);
		if(!$source->isCancelled() and $source->getCause() == EntityDamageEvent::CAUSE_ENTITY_ATTACK){
			$this->attackingTick = 20;
		}
	}

	/**
	 * @param Level   $level
	 * @param Vector3 $v3
	 * @param bool    $hate
	 * @param bool    $reason
	 * @return bool|float|string
	 * 判断某坐标是否可以行走
	 * 并给出原因
	 */
	public function ifjump(Level $level, Vector3 $v3, $hate = false, $reason = false){  //boybook Y轴算法核心函数
		$x = floor($v3->getX());
		$y = floor($v3->getY());
		$z = floor($v3->getZ());

		//echo ($y." ");
		if($this->whatBlock($level, new Vector3($x, $y, $z)) == "air"){
			//echo "前方空气 ";
			if($this->whatBlock($level, new Vector3($x, $y - 1, $z)) == "block" or new Vector3($x, $y - 1, $z) == "climb"){  //方块
				//echo "考虑向前 ";
				if($this->whatBlock($level, new Vector3($x, $y + 1, $z)) == "block" or $this->whatBlock($level, new Vector3($x, $y + 1, $z)) == "half" or $this->whatBlock($level, new Vector3($x, $y + 1, $z)) == "high"){  //上方一格被堵住了
					//echo "上方卡住 \n";
					if($reason) return 'up!';
					return false;  //上方卡住
				}else{
					//echo "GO向前走 \n";
					if($reason) return 'GO';
					return $y;  //向前走
				}
			}elseif($this->whatBlock($level, new Vector3($x, $y - 1, $z)) == "water"){  //水
				//echo "下水游泳 \n";
				if($reason) return 'swim';
				return $y - 1;  //降低一格向前走（下水游泳）
			}elseif($this->whatBlock($level, new Vector3($x, $y - 1, $z)) == "half"){  //半砖
				//echo "下到半砖 \n";
				if($reason) return 'half';
				return $y - 0.5;  //向下跳0.5格
			}elseif($this->whatBlock($level, new Vector3($x, $y - 1, $z)) == "lava"){  //岩浆
				//echo "前方岩浆 \n";
				if($reason) return 'lava';
				return false;  //前方岩浆
			}elseif($this->whatBlock($level, new Vector3($x, $y - 1, $z)) == "air"){  //空气
				//echo "考虑向下跳 ";
				if($this->whatBlock($level, new Vector3($x, $y - 2, $z)) == "block"){
					//echo "GO向下跳 \n";
					if($reason) return 'down';
					return $y - 1;  //向下跳
				}else{ //前方悬崖
					//echo "前方悬崖 \n";
					if($reason) return 'fall';
					if($hate === false){
						return false;
					}else{
						return $y - 1;  //向下跳
					}
				}
			}
		}elseif($this->whatBlock($level, new Vector3($x, $y, $z)) == "water"){  //水
			//echo "正在水中";
			if($this->whatBlock($level, new Vector3($x, $y + 1, $z)) == "water"){  //上面还是水
				//echo "向上游 \n";
				if($reason) return 'inwater';
				return $y + 1;  //向上游，防溺水
			}elseif($this->whatBlock($level, new Vector3($x, $y + 1, $z)) == "block" or $this->whatBlock($level, new Vector3($x, $y + 1, $z)) == "half"){  //上方一格被堵住了
				if($this->whatBlock($level, new Vector3($x, $y - 1, $z)) == "block" or $this->whatBlock($level, new Vector3($x, $y - 1, $z)) == "half"){  //下方一格被也堵住了
					//echo "上下都被卡住 \n";
					if($reason) return 'up!_down!';
					return false;  //上下都被卡住
				}else{
					//echo "向下游 \n";
					if($reason) return 'up!';
					return $y - 1;  //向下游，防卡住
				}
			}else{
				//echo "游泳ing... \n";
				if($reason) return 'swim...';
				return $y;  //向前游
			}
		}elseif($this->whatBlock($level, new Vector3($x, $y, $z)) == "half"){  //半砖
			//echo "前方半砖 \n";
			if($this->whatBlock($level, new Vector3($x, $y + 1, $z)) == "block" or $this->whatBlock($level, new Vector3($x, $y + 1, $z)) == "half" or $this->whatBlock($level, new Vector3($x, $y + 1, $z)) == "high"){  //上方一格被堵住了
				//return false;  //上方卡住
			}else{
				if($reason) return 'halfGO';
				return $y + 0.5;
			}

		}elseif($this->whatBlock($level, new Vector3($x, $y, $z)) == "lava"){  //岩浆
			//echo "前方岩浆 \n";
			if($reason) return 'lava';
			return false;
		}elseif($this->whatBlock($level, new Vector3($x, $y, $z)) == "high"){  //1.5格高方块
			//echo "前方栅栏 \n";
			if($reason) return 'high';
			return false;
		}elseif($this->whatBlock($level, new Vector3($x, $y, $z)) == "climb"){  //梯子
			//echo "前方梯子 \n";
			//return $y;
			if($reason) return 'climb';
			if($hate){
				return $y + 0.7;
			}else{
				return $y + 0.5;
			}
		}else{  //考虑向上
			//echo "考虑向上 ";
			if($this->whatBlock($level, new Vector3($x, $y + 1, $z)) != "air"){  //前方是面墙
				//echo "前方是墙 \n";
				if($reason) return 'wall';
				return false;
			}else{
				if($this->whatBlock($level, new Vector3($x, $y + 2, $z)) == "block" or $this->whatBlock($level, new Vector3($x, $y + 2, $z)) == "half" or $this->whatBlock($level, new Vector3($x, $y + 2, $z)) == "high"){  //上方两格被堵住了
					//echo "2格处被堵 \n";
					if($reason) return 'up2!';
					return false;
				}else{
					//echo "GO向上跳 \n";
					if($reason) return 'upGO';
					return $y + 1;  //向上跳
				}
			}
		}
		return false;
	}

	public function whatBlock(Level $level, $v3){  //boybook的y轴判断法 核心 什么方块？
		$id = $level->getBlockIdAt($v3->x, $v3->y, $v3->z);
		$damage = $level->getBlockDataAt($v3->x, $v3->y, $v3->z);
		switch($id){
			case 0:
			case 6:
			case 27:
			case 30:
			case 31:
			case 37:
			case 38:
			case 39:
			case 40:
			case 50:
			case 51:
			case 63:
			case 66:
			case 68:
			case 78:
			case 111:
			case 141:
			case 142:
			case 171:
			case 175:
			case 244:
			case 323:
				//透明方块
				return "air";
				break;
			case 8:
			case 9:
				//水
				return "water";
				break;
			case 10:
			case 11:
				//岩浆
				return "lava";
				break;
			case 44:
			case 158:
				//半砖
				if($damage >= 8){
					return "block";
				}else{
					return "half";
				}
				break;
			case 64:
				//门
				//var_dump($damage." ");
				//TODO 不知如何判断门是否开启，因为以下条件永远满足
				if(($damage & 0x08) === 0x08){
					return "air";
				}else{
					return "block";
				}
				break;
			case 85:
			case 107:
			case 139:
				//1.5格高的无法跳跃物
				return "high";
				break;
			case 65:
			case 106:
				//可攀爬物
				return "climb";
				break;
			default:
				//普通方块
				return "block";
				break;
		}
	}

	/**
	 * @param $mx
	 * @param $mz
	 * @return float|int
	 * 获取yaw角度
	 */
	public function getMyYaw($mx, $mz){  //根据motion计算转向角度
		//转向计算
		if($mz == 0){  //斜率不存在
			if($mx < 0){
				$yaw = -90;
			}else{
				$yaw = 90;
			}
		}else{  //存在斜率
			if($mx >= 0 and $mz > 0){  //第一象限
				$atan = atan($mx / $mz);
				$yaw = rad2deg($atan);
			}elseif($mx >= 0 and $mz < 0){  //第二象限
				$atan = atan($mx / abs($mz));
				$yaw = 180 - rad2deg($atan);
			}elseif($mx < 0 and $mz < 0){  //第三象限
				$atan = atan($mx / $mz);
				$yaw = -(180 - rad2deg($atan));
			}elseif($mx < 0 and $mz > 0){  //第四象限
				$atan = atan(abs($mx) / $mz);
				$yaw = -(rad2deg($atan));
			}else{
				$yaw = 0;
			}
		}

		$yaw = -$yaw;
		return $yaw;
	}

	/**
	 * @param Vector3 $from
	 * @param Vector3 $to
	 * @return float|int
	 * 获取pitch角度
	 */
	public function getMyPitch(Vector3 $from, Vector3 $to){
		$distance = $from->distance($to);
		$height = $to->y - $from->y;
		if($height > 0){
			return -rad2deg(asin($height / $distance));
		}elseif($height < 0){
			return rad2deg(asin(-$height / $distance));
		}else{
			return 0;
		}
	}
}