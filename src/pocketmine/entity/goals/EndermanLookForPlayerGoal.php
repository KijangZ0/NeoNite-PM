<?php

/*
 * EndermanLookForPlayerGoal - PHP port of the MCPE 0.14.3 EndermanLookForPlayerGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   EndermanLookForPlayerGoal::canUse()             addr 0x00577d88
 *   EndermanLookForPlayerGoal::canContinueToUse()   addr 0x0052bf80
 *   EndermanLookForPlayerGoal::tick()               addr 0x0054d018
 *   EndermanLookForPlayerGoal::start()              addr 0x005004f0
 *   EndermanLookForPlayerGoal::stop()               addr 0x0052c9d0
 *   EndermanLookForPlayerGoal ctor                  addr 0x005120e8
 *     -> NearestAttackableTargetGoal(mob, Player, followDistance =
 *        64, ...)
 *
 * EnderMan ctor registers EndermanLookForPlayerGoal(enderman) at
 * priority 1 in the target selector.
 *
 * canUse: Level::getNearestPlayer(mob, 64.0) +
 *   TargetGoal::_canAttack(player, 0); the player is remembered as
 *   the watcher (unique id temporary pointer).
 * start: setPersistent(); stare timer = 5; teleport counter = 0.
 * canContinueToUse: while a watcher exists - the "staring" latch
 *   (EnderMan +0xd08) skips the look test after it passed once -
 *   EnderMan::_isLookingAtMe(watcher) must hold, then stare at the
 *   watcher (lookControl setLookAt(watcher, 10, 10)); without a
 *   watcher TargetGoal::canContinueToUse.
 * tick:
 *   - watcher set: after the 5 tick stare delay, aggro: mTarget =
 *     watcher, mob->setAttackTarget(watcher), play
 *     "mob.endermen.stare", EnderMan::setCreepy(true) and add the
 *     attacking speed modifier (SPEED_MODIFIER_ATTACKING).
 *   - no watcher (aggro phase): the target looked away and is
 *     farther than 16 blocks (distSq > 256) -> teleport towards it
 *     every 30 ticks (EnderMan::_teleportTowards); the target is
 *     still staring and closer than 4 blocks (distSq < 16) ->
 *     teleport randomly away (EnderMan::_teleport()).
 * stop: clear the watcher, setCreepy(false), remove the speed
 *   modifier, TargetGoal::stop().
 *
 * Deviations: extends TargetGoal directly instead of
 * NearestAttackableTargetGoal - the framework class redeclares the
 * inherited protected $mob as private (a fatal PHP error), so the
 * (fully readable) base logic is inlined.  EnderMan::_isLookingAtMe
 * (addr 0x00511f08), _teleportTowards (0x0054cd88), _teleport
 * (0x0054c598) live on the entity in MCPE but this fork's Enderman
 * has none of them, so they are implemented here: the stare test is
 * the exact Java 1.8 formula (dot(view, dir) > 1 - 0.025 / dist with
 * line of sight, pumpkin helmets block it), teleports pick a safe
 * landing spot by walking the column down like EntityEnderman::
 * teleportTo.  The creepy flag is kept in the dynamic public property
 * $mob->endermanCreepy, the 1.5x attacking speed boost through
 * setMovementSpeed() (no attribute modifiers in this port), and the
 * "mob.endermen.stare" sound is skipped (no named-sound API).
 */

namespace pocketmine\entity\goals;

use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\level\particle\PortalParticle;
use pocketmine\math\Vector3;
use pocketmine\Player;
use pocketmine\utils\BlockIterator;

class EndermanLookForPlayerGoal extends TargetGoal{

	/** @var Player|null the player that is being stared at */
	private $watcher = null;
	/** @var int the stare delay before aggroing (5 ticks) */
	private $stareTimer = 0;
	/** @var int teleport attempt counter */
	private $teleportFails = 0;
	/** @var bool the EnderMan +0xd08 "staring" latch */
	private $staringLatch = false;
	/** @var float|null movement speed before the attacking boost */
	private $baseSpeed = null;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		parent::__construct($mob, false, false, 64.0);
		$this->setRequiredControlFlags(Goal::FLAG_MOVE);
	}

	public function canUse(){
		$player = $this->findNearestPlayer();

		if(!$this->canAttack($player, false)){
			return false;
		}

		$this->watcher = $player;
		return true;
	}

	public function start(){
		parent::start();
		$this->mob->setPersistent();
		$this->stareTimer = 5;
		$this->teleportFails = 0;
		$this->staringLatch = false;
	}

	public function stop(){
		$this->watcher = null;
		$this->staringLatch = false;
		$this->setCreepy(false);
		$this->restoreSpeed();
		parent::stop();
	}

	public function canContinueToUse(){
		$watcher = $this->watcher;
		if($watcher !== null and !$watcher->closed and $watcher->isAlive()){
			if(!$this->staringLatch){
				if(!$this->isLookingAtMe($watcher)){
					return false;
				}
				$this->staringLatch = true;
			}

			$this->mob->getLookControl()->setLookAtEntity($watcher, 10.0, 10.0);
			return true;
		}

		return parent::canContinueToUse();
	}

	public function tick(){
		$mob = $this->mob;

		$watcher = $this->watcher;
		if($watcher !== null and !$watcher->closed and $watcher->isAlive()){
			$this->stareTimer--;

			if($this->stareTimer < 1){
				// stared at for long enough: aggro the watcher
				$this->watcher = null;

				$mob->setTarget($watcher);
				// mob.endermen.stare sound + setCreepy(true)
				$this->setCreepy(true);
				$this->applySpeedBoost();
			}

			return;
		}

		$this->watcher = null;

		$target = $mob->getTarget();
		if($target === null or $target->closed or !$target->isAlive()){
			return;
		}

		$distSq = ($target->x - $mob->x) ** 2
			+ ($target->y - $mob->y) ** 2
			+ ($target->z - $mob->z) ** 2;

		if(!$target instanceof Player or !$this->isLookingAtMe($target)){
			// the target looked away: close the gap by teleporting
			if($distSq > 256.0){
				$this->teleportFails++;

				if($this->teleportFails >= 30){
					if($this->teleportTowards($target)){
						$this->teleportFails = 0;
					}
				}
			}
		}else{
			// still being stared at point blank: escape
			if($distSq < 16.0){
				$this->teleportRandomly();
			}

			$this->teleportFails = 0;
		}
	}

	/**
	 * EnderMan::_isLookingAtMe (addr 0x00511f08, Java 1.8
	 * EntityEnderman.isPlayerStaring): the player looks through a
	 * pumpkin helmet -> false; otherwise the dot product of the
	 * player's view vector with the normalized direction to the
	 * enderman's eye must exceed 1 - 0.025 / dist, and the line of
	 * sight must be clear.
	 *
	 * @param Player $player
	 *
	 * @return bool
	 */
	private function isLookingAtMe(Player $player){
		// carved pumpkin helmet blocks the stare (item id == block id)
		$helmet = $player->getInventory()->getHelmet();
		if($helmet !== null and $helmet->getId() === Block::PUMPKIN){
			return false;
		}

		$mob = $this->mob;

		$view = $player->getDirectionVector();

		$dx = $mob->x - $player->x;
		$dy = ($mob->y + $mob->height / 2.0) - ($player->y + $player->getEyeHeight());
		$dz = $mob->z - $player->z;

		$dist = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
		if($dist < 0.0001){
			return false;
		}

		$dot = ($view->x * $dx + $view->y * $dy + $view->z * $dz) / $dist;

		if($dot <= 1.0 - 0.025 / $dist){
			return false;
		}

		return $this->hasLineOfSight($player);
	}

	/**
	 * The player->canEntityBeSeen(enderman) part of the stare check -
	 * a BlockIterator ray from the player's eyes to the enderman.
	 *
	 * @param Player $player
	 *
	 * @return bool
	 */
	private function hasLineOfSight(Player $player){
		$mob = $this->mob;
		$level = $mob->getLevel();

		$eye = new Vector3($player->x, $player->y + $player->getEyeHeight(), $player->z);
		$targetEye = new Vector3($mob->x, $mob->y + $mob->height / 2.0, $mob->z);

		$dir = $targetEye->subtract($eye);
		$len = $dir->length();
		if($len < 0.0001){
			return true;
		}
		if($len > 128){
			return false;
		}
		$dir = $dir->divide($len);

		try{
			$itr = new BlockIterator($level, $eye, $dir, 0, (int) ceil($len));
			while($itr->valid()){
				$itr->next();
				$block = $itr->current();
				if($block->getId() !== 0 and $block->isSolid()){
					return false;
				}
			}
		}catch(\Exception $e){
			return false;
		}

		return true;
	}

	/**
	 * EnderMan::_teleportTowards(Entity*) (addr 0x0054cd88): pick a
	 * position 16 blocks from the target (in the direction away from
	 * it, as seen from the enderman's eye) with +-4 block jitter.
	 *
	 * @param Creature|Player $target
	 *
	 * @return bool
	 */
	private function teleportTowards($target){
		$mob = $this->mob;
		$rand = $mob->aiRandom;

		$dx = $mob->x - $target->x;
		$dy = ($mob->y + $mob->height / 2.0) - ($target->y + $target->getEyeHeight());
		$dz = $mob->z - $target->z;

		$dist = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
		if($dist < 0.0001){
			return false;
		}

		$dirX = $dx / $dist;
		$dirY = $dy / $dist;
		$dirZ = $dz / $dist;

		if($rand !== null){
			$jx = ($rand->nextFloat() - 0.5) * 8.0;
			$jz = ($rand->nextFloat() - 0.5) * 8.0;
			$jy = $rand->nextBoundedInt(16) - 8;
		}else{
			$jx = (mt_rand() / mt_getrandmax() - 0.5) * 8.0;
			$jz = (mt_rand() / mt_getrandmax() - 0.5) * 8.0;
			$jy = mt_rand(-8, 7);
		}

		$x = $mob->x - $dirX * 16.0 + $jx;
		$y = $mob->y - $dirY * 16.0 + $jy;
		$z = $mob->z - $dirZ * 16.0 + $jz;

		return $this->teleportTo($x, $y, $z);
	}

	/**
	 * EnderMan::_teleport() (random teleport, Java 1.8
	 * EntityEnderman.teleportRandomly): +-32 block jitter.
	 *
	 * @return bool
	 */
	private function teleportRandomly(){
		$mob = $this->mob;
		$rand = $mob->aiRandom;

		if($rand !== null){
			$x = $mob->x + ($rand->nextFloat() - 0.5) * 64.0;
			$y = $mob->y + $rand->nextBoundedInt(64) - 32;
			$z = $mob->z + ($rand->nextFloat() - 0.5) * 64.0;
		}else{
			$x = $mob->x + (mt_rand() / mt_getrandmax() - 0.5) * 64.0;
			$y = $mob->y + mt_rand(-32, 31);
			$z = $mob->z + (mt_rand() / mt_getrandmax() - 0.5) * 64.0;
		}

		return $this->teleportTo($x, $y, $z);
	}

	/**
	 * EnderMan::_teleport(Vec3 const&) (addr 0x0054c598): walk the
	 * column below the target position down to a solid floor, then
	 * move there when the spot has no colliding blocks and no liquid
	 * (portal particles around the jump).
	 *
	 * @param float $x
	 * @param float $y
	 * @param float $z
	 *
	 * @return bool
	 */
	private function teleportTo($x, $y, $z){
		$mob = $this->mob;
		$level = $mob->getLevel();

		$bx = (int) floor($x);
		$bz = (int) floor($z);

		// BlockSource::hasChunksAt(pos, 1)
		if(!$level->isChunkLoaded($bx >> 4, $bz >> 4)){
			return false;
		}

		for($by = (int) floor($y); $by > 0; $by--){
			$floor = $level->getBlock(new Vector3($bx, $by - 1, $bz));
			if($floor === null or !$floor->isSolid()){
				continue;
			}

			$feet = $mob->whatBlock($level, new Vector3($bx, $by, $bz));
			$head = $mob->whatBlock($level, new Vector3($bx, $by + 1, $bz));

			if($feet === "block" or $feet === "high" or $feet === "lava"
				or $head === "block" or $head === "high" or $head === "lava"
				or $feet === "water"){
				// no collision / no liquid check failed
				return false;
			}

			$old = new Vector3($mob->x, $mob->y, $mob->z);
			$mob->teleport(new Vector3($bx + 0.5, $by, $bz + 0.5), $mob->yaw, $mob->pitch);

			// portal particle trail
			for($i = 0; $i < 4; $i++){
				$level->addParticle(new PortalParticle($old->add(mt_rand(-100, 100) / 500, mt_rand(0, 200) / 100, mt_rand(-100, 100) / 500)));
				$level->addParticle(new PortalParticle($mob->add(mt_rand(-100, 100) / 500, mt_rand(0, 200) / 100, mt_rand(-100, 100) / 500)));
			}

			return true;
		}

		return false;
	}

	/**
	 * EnderMan::_setCreepy - the "screaming" state (synched data 0x12
	 * = key 18), driven by Enderman::setCreepy (the ANGRY flag bit on
	 * 0.16+, which the metadata writer maps per protocol).
	 *
	 * @param bool $creepy
	 */
	private function setCreepy($creepy){
		if(method_exists($this->mob, "setCreepy")){
			$this->mob->setCreepy($creepy);
		}
	}

	/**
	 * EnderMan::SPEED_MODIFIER_ATTACKING (+6.0 on the MOVEMENT_SPEED
	 * attribute, Java EntityEnderman$AIFindPlayer parity - the angry
	 * enderman charges its target). This port maps the attribute
	 * straight to per-tick motion, so the boost is clamped to a run
	 * the 0.14-0.16 clients can still render (about 7-8 blocks/s
	 * instead of a blur).
	 */
	private function applySpeedBoost(){
		if($this->baseSpeed === null){
			$this->baseSpeed = $this->mob->getMovementSpeed();
			$boosted = $this->baseSpeed + 6.0;
			if($boosted > 1.1){
				$boosted = 1.1;
			}
			$this->mob->setMovementSpeed($boosted);
		}
	}

	private function restoreSpeed(){
		if($this->baseSpeed !== null){
			$this->mob->setMovementSpeed($this->baseSpeed);
			$this->baseSpeed = null;
		}
	}

	/**
	 * Level::getNearestPlayer(mob, 64.0) - nearest online, living,
	 * non-creative/spectator player within the follow distance.
	 *
	 * @return Player|null
	 */
	private function findNearestPlayer(){
		$mob = $this->mob;
		$range = $this->getFollowDistance();
		$best = null;
		$bestDistSq = $range * $range;

		foreach($mob->getLevel()->getPlayers() as $player){
			if(!$player->isOnline() or !$player->isAlive() or $player->isCreative() or $player->isSpectator()){
				continue;
			}
			$distSq = ($player->x - $mob->x) ** 2 + ($player->y - $mob->y) ** 2 + ($player->z - $mob->z) ** 2;
			if($distSq < $bestDistSq){
				$bestDistSq = $distSq;
				$best = $player;
			}
		}

		return $best;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "EndermanLookForPlayer";
	}
}
